<?php

/**
 * @file
 * Public verification of a payment receipt by its security code (SPEC 147).
 *
 * The QR of a receipt carries {base}/verificar/{security_code}. This file
 * answers that URL: it finds the receipt version by its code and tells anyone,
 * without login, whether it is valid, voided or superseded, showing only the
 * minimum needed to compare it with the paper.
 *
 * NOTHING FROM THE BILLING SNAPSHOT EVER LEAVES THIS FILE. The URL is opened
 * by whoever holds a photo of the QR, so the result is the receipt number, its
 * payment date, its version, its issue date, the amount and the condominium,
 * and nothing else.
 */

/**
 * Placeholder of a datum whose source node no longer exists.
 */
define('MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING', '—');

/**
 * Normalizes a security code typed or pasted by a person.
 *
 * A printed code is read aloud, copied in groups or typed in lower case, so
 * whitespace and hyphens are dropped and the rest is upper-cased. The result
 * is NOT guaranteed to be a valid code: myapi_payment_receipt_verify_code_is_valid()
 * decides that.
 *
 * @param mixed $code
 *   The raw value from the path or from the manual field.
 *
 * @return string
 *   The normalized value; '' for anything that is not a string.
 */
function myapi_payment_receipt_verify_normalize($code) {
  if (!is_string($code)) {
    return '';
  }

  return strtoupper((string) preg_replace('/[\s\-]+/', '', $code));
}

/**
 * Whether a normalized value has the shape of a security code (SPEC 138).
 *
 * Exactly MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH characters of
 * MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET, which has no 0, O, 1 or I.
 *
 * @param string $code
 *   A value already normalized.
 *
 * @return bool
 */
function myapi_payment_receipt_verify_code_is_valid($code) {
  if (!is_string($code)) {
    return FALSE;
  }

  $pattern = '/^[' . preg_quote(MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET, '/') . ']{' . MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH . '}$/D';

  return preg_match($pattern, $code) === 1;
}

/**
 * Looks a receipt version up by its security code.
 *
 * NULL covers four cases on purpose, and the caller cannot tell them apart: a
 * malformed code, a code that does not exist, and a row that is still
 * 'pending' or 'failed'. An identical answer does not reveal whether a code
 * exists.
 *
 * A malformed code returns before any query: the database is never asked
 * about a value that cannot be a code.
 *
 * The payment date, the amount and the condominium are read live, from the
 * payment node and the condominium node: the receipt row does not store them. When either node is
 * gone its datum is MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING and the result does
 * not change.
 *
 * @param mixed $code
 *   The code, normalized or not.
 *
 * @return array|null
 *   NULL when not found, or exactly these keys:
 *   - result: 'valid', 'voided' or 'superseded'.
 *   - number: the receipt number label.
 *   - paid: field_fecha_de_pago of the payment as the PDF prints it
 *     ("03/07/2026"): the one date that is on the paper.
 *   - version: the version of the row, int.
 *   - issued: the 'created' timestamp of the row, int.
 *   - amount: field_valor of the payment as the PDF prints it ("$125.50").
 *   - condominium: the title of the condominium node.
 */
function myapi_payment_receipt_verify_lookup($code) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $code = myapi_payment_receipt_verify_normalize($code);
  if (!myapi_payment_receipt_verify_code_is_valid($code)) {
    return NULL;
  }

  $row = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['condominium_nid', 'number', 'version', 'payment_nid', 'status', 'created'])
    ->condition('r.security_code', $code)
    ->range(0, 1)
    ->execute()
    ->fetchObject();
  if (!$row) {
    return NULL;
  }

  $results = [
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED  => 'valid',
    MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED     => 'voided',
    MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED => 'superseded',
  ];
  $status = isset($row->status) ? (string) $row->status : '';
  if (!isset($results[$status])) {
    return NULL;
  }

  return [
    'result'      => $results[$status],
    'number'      => myapi_payment_receipt_number_label($row->number),
    'paid'        => myapi_payment_receipt_verify_payment_date($row->payment_nid),
    'version'     => (int) $row->version,
    'issued'      => (int) $row->created,
    'amount'      => myapi_payment_receipt_verify_amount($row->payment_nid),
    'condominium' => myapi_payment_receipt_verify_condominium($row->condominium_nid),
  ];
}

/**
 * The amount of a payment, formatted as the receipt PDF prints it.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return string
 *   "$125.50", or the placeholder when the node or its amount is missing.
 */
function myapi_payment_receipt_verify_amount($payment_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $node = node_load((int) $payment_nid);
  if (!$node) {
    return MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING;
  }

  $amount = myapi_payment_receipt_pdf_amount(myapi_payment_receipt_pdf_field($node, 'field_valor', 'value'));

  return $amount === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING : '$' . $amount;
}

/**
 * The payment date of a payment, formatted as the receipt PDF prints it.
 *
 * It is the only date printed on the receipt, so it is the one a person can
 * compare with the paper; the issue date of the row is not on it.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return string
 *   "03/07/2026", or the placeholder when the node or its date is missing.
 */
function myapi_payment_receipt_verify_payment_date($payment_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $node = node_load((int) $payment_nid);
  if (!$node) {
    return MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING;
  }

  $date = myapi_payment_receipt_pdf_date_numeric(
    myapi_payment_receipt_pdf_date(myapi_payment_receipt_pdf_field($node, 'field_fecha_de_pago', 'value'))
  );

  return $date === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING : $date;
}

/**
 * The name of the issuing condominium: the title of its node.
 *
 * @param int $condominium_nid
 *   The condominium node id.
 *
 * @return string
 *   The title, or the placeholder when the node is gone or has no title.
 */
function myapi_payment_receipt_verify_condominium($condominium_nid) {
  $node = node_load((int) $condominium_nid);
  $title = $node && isset($node->title) ? trim((string) $node->title) : '';

  return $title === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING : $title;
}

/**
 * The translated texts of the verification page, by short name.
 *
 * Every catalogue key of the page is named here and nowhere else, so the page
 * builder works with 'valid' or 'label_amount' and a key cannot be mistyped in
 * the middle of the HTML.
 *
 * @param string|null $lang
 *   'es' or 'en'; NULL resolves it from the request (Accept-Language).
 *
 * @return array
 *   Short name => translated text.
 */
function myapi_payment_receipt_verify_texts($lang = NULL) {
  $keys = [
    'title'              => 'receipt_verify_title',
    'valid'              => 'receipt_verify_valid',
    'voided'             => 'receipt_verify_voided',
    'superseded'         => 'receipt_verify_superseded',
    'not_found'          => 'receipt_verify_not_found',
    'too_many_attempts'  => 'receipt_verify_too_many_attempts',
    'label_number'       => 'receipt_verify_label_number',
    'label_paid'         => 'receipt_verify_label_paid',
    'label_version'      => 'receipt_verify_label_version',
    'label_issued'       => 'receipt_verify_label_issued',
    'label_amount'       => 'receipt_verify_label_amount',
    'label_condominium'  => 'receipt_verify_label_condominium',
    'form_label'         => 'receipt_verify_form_label',
    'form_label_code'    => 'receipt_verify_form_label_code',
    'form_submit'        => 'receipt_verify_form_submit',
  ];

  $texts = [];
  foreach ($keys as $name => $key) {
    $texts[$name] = myapi_t($key, [], $lang);
  }

  return $texts;
}

/**
 * Page callback of GET verificar: the manual code field.
 *
 * The only way to verify a receipt issued before SPEC 147, whose QR shows the
 * raw code instead of a URL. The field submits by GET to this same path as
 * ?code=…; the value is normalized and the browser is redirected to
 * verificar/<code>, so a typed code and a scanned one end at the same URL.
 *
 * This path is not rate limited: it never reads the database.
 */
function myapi_payment_receipt_verify_form_page() {
  if (!myapi_payment_receipt_verify_method_is_read()) {
    myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html('form'), 405, ['Allow' => 'GET, HEAD']);
  }

  $typed = isset($_GET['code']) && is_string($_GET['code']) ? $_GET['code'] : '';
  // Whatever is left after the normalization goes into a path, so it is
  // reduced to letters and digits and capped: the result page decides whether
  // it is a code, and answers "not found" when it is not.
  $code = substr((string) preg_replace('/[^A-Z0-9]+/', '', myapi_payment_receipt_verify_normalize($typed)), 0, 40);

  if ($code === '') {
    myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html('form'), 200);
  }

  myapi_payment_receipt_verify_send('', 302, ['Location' => myapi_payment_receipt_verify_path($code)]);
}

/**
 * Page callback of GET verificar/%: the result of verifying one code.
 *
 * 200 for a receipt that is valid, voided or superseded, with its minimum
 * data; 404 for everything else, with a body that is byte-for-byte the same
 * whether the code is malformed, unknown, or belongs to a receipt that is
 * still pending or failed.
 *
 * 429 once the IP has made its 30 requests of the hour (configurable): the
 * limit bounds the cost of a public page, it is not what protects the code.
 *
 * The code itself is never printed back: the page would otherwise carry it
 * into screenshots, and the "not found" body would differ per request.
 *
 * @param mixed $code
 *   The path argument, not yet normalized.
 * @param mixed ...$extra
 *   Path segments after the code, which Drupal appends to the arguments. Any
 *   of them makes the request "not found".
 */
function myapi_payment_receipt_verify_page($code = '', ...$extra) {
  if (!myapi_payment_receipt_verify_method_is_read()) {
    myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html('form'), 405, ['Allow' => 'GET, HEAD']);
  }

  // Every request to this path counts against the IP, whatever its outcome:
  // the check and the registration both happen before the lookup, so the
  // request that exceeds the limit never reaches the database.
  module_load_include('inc', 'myapi', 'includes/myapi.flood');
  $ip = ip_address();
  if (!myapi_flood_is_allowed('myapi_receipt_verify_ip', $ip, 'myapi_flood_receipt_verify_ip_limit', 'myapi_flood_receipt_verify_ip_window')) {
    myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html('too_many_attempts'), 429);
  }
  myapi_flood_register('myapi_receipt_verify_ip', $ip, 'myapi_flood_receipt_verify_ip_window');

  // One URL per receipt: verificar/<code>/anything is not a second address of
  // the same page. Checked after the limit, so it counts like any other miss.
  $found = $extra ? NULL : myapi_payment_receipt_verify_lookup($code);

  if ($found === NULL) {
    myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html('not_found'), 404);
  }

  myapi_payment_receipt_verify_send(myapi_payment_receipt_verify_html($found['result'], $found), 200);
}

/**
 * The root-relative path of the verification page, always in its clean form.
 *
 * Not url(): with the clean_url variable off, url() answers "?q=verificar",
 * and a GET form whose action has a query string loses it on submit. The URL
 * printed in the QR is the clean one in every environment, so the page links
 * to itself the same way the paper does.
 *
 * @param string $code
 *   A value already reduced to letters and digits, or '' for the form page.
 *
 * @return string
 *   "/verificar" or "/verificar/<code>", under the site's base path.
 */
function myapi_payment_receipt_verify_path($code = '') {
  $base = isset($GLOBALS['base_path']) && is_string($GLOBALS['base_path']) ? $GLOBALS['base_path'] : '/';

  return $base . 'verificar' . ($code === '' ? '' : '/' . $code);
}

/**
 * Whether the request is a read: the page answers GET (and HEAD) only.
 *
 * @return bool
 */
function myapi_payment_receipt_verify_method_is_read() {
  module_load_include('inc', 'myapi', 'includes/myapi.request');

  return in_array(myapi_request_method(), ['GET', 'HEAD'], TRUE);
}

/**
 * Sends one response of the verification page and ends the request.
 *
 * The privacy headers go on EVERY response, the redirect and the errors
 * included: the URL carries the security code, so it must not be cached, sent
 * as a referrer to another site, indexed, or framed by another page.
 *
 * @param string $html
 *   The full document; '' for a redirect.
 * @param int $status
 *   200, 302, 404, 405 or 429.
 * @param array $headers
 *   Extra headers, name => value.
 */
function myapi_payment_receipt_verify_send($html, $status, array $headers = []) {
  $reasons = [
    200 => 'OK',
    302 => 'Found',
    404 => 'Not Found',
    405 => 'Method Not Allowed',
    429 => 'Too Many Requests',
  ];

  drupal_add_http_header('Status', $status . ' ' . $reasons[$status]);
  drupal_add_http_header('Content-Type', 'text/html; charset=utf-8');
  drupal_add_http_header('Cache-Control', 'no-store');
  drupal_add_http_header('Referrer-Policy', 'no-referrer');
  drupal_add_http_header('X-Robots-Tag', 'noindex, nofollow');
  // The page exits before drupal_deliver_html_page(), which is what normally
  // sends X-Frame-Options, so framing is refused here. The policy also states
  // what the document is made of: inline styles, one inline image, a form
  // that posts to this site, and nothing else.
  drupal_add_http_header('X-Frame-Options', 'DENY');
  drupal_add_http_header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
  foreach ($headers as $name => $value) {
    drupal_add_http_header($name, $value);
  }

  print $html;
  drupal_exit();
}

/**
 * Builds the standalone HTML document of the verification page.
 *
 * No Drupal theme, menus or blocks: one card with the logo, the result, its
 * data and the manual field. Everything is inline, the logo included, so the
 * page makes no second request.
 *
 * @param string $state
 *   'form' (the field alone), 'valid', 'voided', 'superseded', 'not_found' or
 *   'too_many_attempts'.
 * @param array|null $data
 *   The array of myapi_payment_receipt_verify_lookup() for the three states
 *   that show data; ignored otherwise.
 *
 * @return string
 *   The full HTML document.
 */
function myapi_payment_receipt_verify_html($state, $data = NULL) {
  $texts = myapi_payment_receipt_verify_texts();
  $with_data = ['valid' => 'ok', 'voided' => 'bad', 'superseded' => 'warn'];
  $without_data = ['not_found' => 'none', 'too_many_attempts' => 'none'];

  $result_html = '';
  if (isset($with_data[$state]) || isset($without_data[$state])) {
    $tone = isset($with_data[$state]) ? $with_data[$state] : $without_data[$state];
    $result_html = '<p class="result result-' . $tone . '" role="status">' . check_plain($texts[$state]) . '</p>';
  }

  $data_html = '';
  if (isset($with_data[$state]) && is_array($data)) {
    $rows = [
      'label_number'      => $data['number'],
      'label_paid'        => $data['paid'],
      'label_version'     => (string) $data['version'],
      'label_issued'      => format_date((int) $data['issued'], 'custom', 'd/m/Y'),
      'label_amount'      => $data['amount'],
      'label_condominium' => $data['condominium'],
    ];
    foreach ($rows as $label => $value) {
      $data_html .= '<div class="row"><dt>' . check_plain($texts[$label]) . '</dt><dd>' . check_plain($value) . '</dd></div>';
    }
    $data_html = '<dl>' . $data_html . '</dl>';
  }

  // On its own the field asks for the code; under a result it offers to
  // verify another receipt, since the one just scanned is already answered.
  $form_label = $state === 'form' ? $texts['form_label_code'] : $texts['form_label'];

  // The field is never pre-filled: a result page does not print its own code.
  $form_html = '<form method="get" action="' . check_plain(myapi_payment_receipt_verify_path()) . '">'
    . '<label for="code">' . check_plain($form_label) . '</label>'
    . '<input type="text" id="code" name="code" required maxlength="60" autocomplete="off" autocapitalize="characters" spellcheck="false">'
    . '<button type="submit">' . check_plain($texts['form_submit']) . '</button>'
    . '</form>';

  $title = check_plain($texts['title']);

  return '<!DOCTYPE html><html lang="' . check_plain(myapi_get_lang()) . '"><head>'
    . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">'
    . '<title>' . $title . '</title>'
    . '<style>' . myapi_payment_receipt_verify_css() . '</style>'
    . '</head><body><main class="card">'
    . '<div class="logo">' . myapi_payment_receipt_verify_logo() . '<span>CrespCord</span></div>'
    . '<h1>' . $title . '</h1>'
    . $result_html
    . $data_html
    . $form_html
    . '</main></body></html>';
}

/**
 * The CrespCord icon as an inline <img>, or '' when the asset is unreadable.
 *
 * A data URI on purpose: the page stays one self-contained document and the
 * browser makes no request that could carry the verification URL elsewhere.
 *
 * @return string
 *   Raw markup, safe to embed as-is (no user input).
 */
function myapi_payment_receipt_verify_logo() {
  $path = dirname(__DIR__) . '/assets/crespcord-icon.png';
  $bytes = is_readable($path) ? file_get_contents($path) : FALSE;
  if ($bytes === FALSE || $bytes === '') {
    return '';
  }

  return '<img src="data:image/png;base64,' . base64_encode($bytes) . '" width="40" height="40" alt="">';
}

/**
 * Styles of the verification page.
 *
 * Inline because the page does not use the theme layer. Sized for a phone
 * first: one column, readable without zoom at 375 px.
 *
 * @return string
 *   Raw CSS, safe to embed as-is (no user input).
 */
function myapi_payment_receipt_verify_css() {
  return <<<'CSS'
*{box-sizing:border-box;}
body{margin:0;min-height:100vh;display:flex;align-items:flex-start;justify-content:center;padding:24px 16px;background:#F3ECE4;color:#2B1D14;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;}
.card{width:100%;max-width:420px;background:#FCFAF7;border:1px solid #E4D8CC;border-radius:16px;padding:28px 20px;}
.logo{display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:16px;}
.logo img{border-radius:50%;}
.logo span{font-weight:700;font-size:18px;letter-spacing:0.02em;color:#4A3326;}
h1{margin:0 0 20px;font-size:16px;font-weight:600;color:#74513E;text-align:center;}
.result{margin:0 0 20px;padding:16px;border-radius:12px;font-size:20px;font-weight:700;line-height:1.3;text-align:center;}
.result-ok{background:#E2F1E8;color:#2C6145;}
.result-bad{background:#F8E3DF;color:#9C382E;}
.result-warn{background:#FBEFD5;color:#7A5410;}
.result-none{background:#ECE6DF;color:#4A3326;}
dl{margin:0 0 24px;}
.row{display:flex;justify-content:space-between;gap:16px;padding:10px 0;border-bottom:1px solid #E4D8CC;}
dt{font-size:14px;color:#74513E;}
dd{margin:0;font-size:15px;font-weight:600;text-align:right;overflow-wrap:anywhere;}
label{display:block;font-size:13px;font-weight:600;color:#4A3326;margin-bottom:6px;}
input[type=text]{width:100%;padding:12px 14px;border:1px solid #D6C5B6;border-radius:10px;font-size:16px;font-family:ui-monospace,Menlo,Consolas,monospace;background:#fff;color:#2B1D14;text-transform:uppercase;}
input:focus{outline:2px solid #74513E;outline-offset:1px;}
button{width:100%;margin-top:12px;padding:13px;border:none;border-radius:10px;background:#4A3326;color:#fff;font-size:15px;font-weight:600;cursor:pointer;}
CSS;
}

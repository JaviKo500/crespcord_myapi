<?php

/**
 * @file
 * Data collection for the payment receipt PDF (SPEC 139).
 *
 * Two halves, kept apart so each can be tested on its own:
 *  - myapi_payment_receipt_pdf_data() reads the database and builds a plain
 *    array, no TCPDF involved;
 *  - myapi_payment_receipt_pdf_build() draws that array with TCPDF, no
 *    database involved (SPEC 139, myapi_payment_receipt_pdf_render() is the
 *    entry point that chains both).
 *
 * A missing OPTIONAL value is never an error: every text key is a string,
 * absent data is '' and prints as "S/N". An exception is thrown only when the
 * document cannot be built at all (see myapi_payment_receipt_pdf_data()).
 */

/**
 * Builds the data array for one receipt version.
 *
 * Reads myapi_payment_receipts (SPEC 138), the issuing 'condominio' node, the
 * 'pagos' node and the payer snapshot taken at emission time
 * (myapi_payment_receipts.billing_snapshot, a JSON object with exactly the six
 * keys first_name, last_name, document_number, email, address, phone).
 *
 * @param int $receipt_id
 *   myapi_payment_receipts.id.
 *
 * @return array
 *   [
 *     'receipt' => [
 *       'number' => int, 'version' => int,
 *       'security_code' => string (raw; the QR carries its verification
 *         URL, SPEC 147),
 *       'barcode' => string "{condominium_nid}-{number}",
 *       'issued' => string "dd/mm/yyyy" from the row's 'created' ('' when
 *         absent); printed in the closing line (SPEC 147),
 *       'status' => string (myapi_payment_receipts.status; 'voided' draws
 *         the "ANULADO" watermark, SPEC 145),
 *     ],
 *     'condominium' => [
 *       'name' => string, 'ruc' => string, 'phone' => string,
 *       'address' => string, 'logo_path' => string|NULL (local readable path),
 *     ],
 *     'company' => [
 *       'logo_path' => string|NULL (local readable path),
 *     ],
 *     'payer' => [
 *       'first_name' => string, 'last_name' => string,
 *       'document_number' => string, 'email' => string,
 *       'address' => string, 'phone' => string,
 *     ],
 *     'payment' => [
 *       'date' => string (YYYY-MM-DD, '' if none),
 *       'period' => string ("Julio 2026", '' if no date),
 *       'amount' => string (2 decimals, '' if field_valor empty),
 *       'method' => string, 'bank' => string, 'reference' => string,
 *       'detail' => string,
 *     ],
 *   ]
 *   Every text value is a string, never NULL; absent data is ''.
 *
 * @throws InvalidArgumentException
 *   When no receipt exists with that id.
 * @throws RuntimeException
 *   When the 'pagos' node or the 'condominio' node of the receipt does not
 *   exist, or billing_snapshot is not valid JSON or lacks any of the six keys.
 */
function myapi_payment_receipt_pdf_data($receipt_id) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $receipt_id = (int) $receipt_id;

  $receipt = myapi_payment_receipt_load($receipt_id);

  if (!$receipt) {
    throw new InvalidArgumentException(
      'No existe ningún comprobante con id ' . $receipt_id . '.'
    );
  }

  $condominium_nid = (int) $receipt->condominium_nid;
  $payment_nid = (int) $receipt->payment_nid;
  $number = (int) $receipt->number;
  $version = (int) $receipt->version;
  if ($version < 1) {
    $version = 1;
  }

  // The payment node.
  $payment_node = node_load($payment_nid);
  if (!$payment_node || (isset($payment_node->type) && $payment_node->type !== 'pagos')) {
    throw new RuntimeException(
      'El nodo pagos ' . $payment_nid . ' del comprobante ' . $receipt_id . ' no existe.'
    );
  }

  // The issuing condominium node.
  $condominium = node_load($condominium_nid);
  if (!$condominium || (isset($condominium->type) && $condominium->type !== 'condominio')) {
    throw new RuntimeException(
      'El nodo condominio ' . $condominium_nid . ' del comprobante ' . $receipt_id . ' no existe.'
    );
  }

  $payer = myapi_payment_receipt_pdf_billing_snapshot($receipt->billing_snapshot, $receipt_id);

  // --- Condominium -------------------------------------------------------
  $condominium_data = [
    'name'      => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_node_title($condominium)),
    'ruc'       => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($condominium, 'field_ruc', 'value')),
    'phone'     => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($condominium, 'field_telefono', 'value')),
    'address'   => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($condominium, 'field_direccion', 'value')),
    'logo_path' => myapi_payment_receipt_pdf_logo_path($condominium),
  ];

  // --- Payment -----------------------------------------------------------
  $raw_date = myapi_payment_receipt_pdf_field($payment_node, 'field_fecha_de_pago', 'value');
  $date = myapi_payment_receipt_pdf_date($raw_date);

  $bank = '';
  $banco_tid = myapi_payment_receipt_pdf_field($payment_node, 'field_banco', 'tid');
  if ($banco_tid !== NULL && $banco_tid !== '' && (int) $banco_tid > 0) {
    $term = taxonomy_term_load((int) $banco_tid);
    if ($term && isset($term->name)) {
      $bank = myapi_payment_receipt_pdf_text($term->name);
    }
  }

  $payment_data = [
    'date'      => $date,
    'period'    => myapi_payment_receipt_pdf_period($date),
    'amount'    => myapi_payment_receipt_pdf_amount(myapi_payment_receipt_pdf_field($payment_node, 'field_valor', 'value')),
    'method'    => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($payment_node, 'field_forma_de_pago', 'value')),
    'bank'      => $bank,
    'reference' => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($payment_node, 'field_referencia', 'value')),
    'detail'    => myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($payment_node, 'field_detalle', 'value')),
  ];

  return [
    'receipt' => [
      'number'        => $number,
      'version'       => $version,
      'security_code' => myapi_payment_receipt_pdf_text(isset($receipt->security_code) ? $receipt->security_code : ''),
      'barcode'       => $condominium_nid . '-' . $number,
      'issued'        => myapi_payment_receipt_issued_label(isset($receipt->created) ? $receipt->created : NULL),
      'status'        => myapi_payment_receipt_pdf_text(isset($receipt->status) ? $receipt->status : ''),
    ],
    'condominium' => $condominium_data,
    'company'     => ['logo_path' => myapi_payment_receipt_pdf_company_logo_path()],
    'payer'       => $payer,
    'payment'     => $payment_data,
  ];
}

/**
 * Parses billing_snapshot (JSON) into the six payer keys.
 *
 * @param string $json
 *   Raw JSON stored in myapi_payment_receipts.billing_snapshot.
 * @param int $receipt_id
 *   Receipt id, for error messages.
 *
 * @return array
 *   first_name, last_name, document_number, email, address, phone — all
 *   strings, absent values ''.
 *
 * @throws RuntimeException
 *   When $json is not valid JSON, not an object, or any of the six keys is
 *   missing.
 */
function myapi_payment_receipt_pdf_billing_snapshot($json, $receipt_id) {
  $keys = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

  if (!is_string($json) || $json === '') {
    throw new RuntimeException(
      'billing_snapshot del comprobante ' . (int) $receipt_id . ' no es JSON válido.'
    );
  }

  $snapshot = json_decode($json, TRUE);
  if (!is_array($snapshot)) {
    throw new RuntimeException(
      'billing_snapshot del comprobante ' . (int) $receipt_id . ' no es JSON válido.'
    );
  }

  foreach ($keys as $key) {
    if (!array_key_exists($key, $snapshot)) {
      throw new RuntimeException(
        'billing_snapshot del comprobante ' . (int) $receipt_id . ' no trae la clave "' . $key . '".'
      );
    }
  }

  $payer = [];
  foreach ($keys as $key) {
    $payer[$key] = myapi_payment_receipt_pdf_text($snapshot[$key]);
  }

  return $payer;
}

/**
 * Reads one item field value from a node, language-neutral first.
 *
 * @param object $node
 *   Loaded node.
 * @param string $field
 *   Field machine name, e.g. 'field_ruc'.
 * @param string $key
 *   Item key inside the first item: 'value', 'tid', 'fid', ...
 *
 * @return mixed
 *   The raw stored value, or NULL when absent.
 */
function myapi_payment_receipt_pdf_field($node, $field, $key = 'value') {
  if (!is_object($node) || !isset($node->{$field}) || !is_array($node->{$field}) || empty($node->{$field})) {
    return NULL;
  }

  $languages = $node->{$field};
  $lang_key = defined('LANGUAGE_NONE') ? LANGUAGE_NONE : 'und';
  if (isset($languages[$lang_key]) && is_array($languages[$lang_key])) {
    $items = $languages[$lang_key];
  }
  else {
    // No LANGUAGE_NONE bucket: take the first language present.
    $items = reset($languages);
  }

  if (!is_array($items) || empty($items)) {
    return NULL;
  }

  // Single-value fields are one item at [0]; read first item only.
  $first = reset($items);
  if (!is_array($first) || !array_key_exists($key, $first)) {
    return NULL;
  }

  return $first[$key];
}

/**
 * Node title as string.
 */
function myapi_payment_receipt_pdf_node_title($node) {
  if (is_object($node) && isset($node->title)) {
    return $node->title;
  }
  return '';
}

/**
 * Normalizes any scalar/NULL to a trimmed string; never returns NULL.
 *
 * @return string
 */
function myapi_payment_receipt_pdf_text($value) {
  if ($value === NULL) {
    return '';
  }
  if (is_bool($value)) {
    return $value ? '1' : '';
  }
  if (is_array($value) || is_object($value)) {
    return '';
  }
  return (string) $value;
}

/**
 * Whether a string is '' or only whitespace.
 */
function myapi_payment_receipt_pdf_blank($value) {
  return trim((string) $value) === '';
}

/**
 * First 10 characters of a stored field_fecha_de_pago, as YYYY-MM-DD.
 *
 * field_fecha_de_pago is stored 'Y-m-d\TH:i:s' (SPEC 20); a date-only
 * 'Y-m-d' is accepted too. Returns '' when empty or not a real calendar date.
 *
 * @return string
 */
function myapi_payment_receipt_pdf_date($raw) {
  if ($raw === NULL || !is_string($raw) && !is_numeric($raw)) {
    return '';
  }
  $value = substr(trim((string) $raw), 0, 10);
  if (strlen($value) !== 10) {
    return '';
  }
  $year = (int) substr($value, 0, 4);
  $month = (int) substr($value, 5, 2);
  $day = (int) substr($value, 8, 2);
  if (substr($value, 4, 1) !== '-' || substr($value, 7, 1) !== '-') {
    return '';
  }
  if (!checkdate($month, $day, $year)) {
    return '';
  }
  return $value;
}

/**
 * Payment period in Spanish: "Julio 2026". '' when no valid date.
 */
function myapi_payment_receipt_pdf_period($date) {
  if ($date === '' || strlen($date) < 10) {
    return '';
  }
  $year = (int) substr($date, 0, 4);
  $month = (int) substr($date, 5, 2);
  if ($month < 1 || $month > 12) {
    return '';
  }
  return myapi_payment_receipt_pdf_spanish_month($month) . ' ' . $year;
}

/**
 * Spanish month name, capitalized: 1 => 'Enero' ... 12 => 'Diciembre'.
 */
function myapi_payment_receipt_pdf_spanish_month($month) {
  $months = [
    1  => 'Enero',
    2  => 'Febrero',
    3  => 'Marzo',
    4  => 'Abril',
    5  => 'Mayo',
    6  => 'Junio',
    7  => 'Julio',
    8  => 'Agosto',
    9  => 'Septiembre',
    10 => 'Octubre',
    11 => 'Noviembre',
    12 => 'Diciembre',
  ];
  return isset($months[(int) $month]) ? $months[(int) $month] : '';
}

/**
 * field_valor with exactly 2 decimals ("125.50"). '' when empty/non-numeric.
 */
function myapi_payment_receipt_pdf_amount($raw) {
  if ($raw === NULL || $raw === '' || (is_string($raw) && trim($raw) === '')) {
    return '';
  }
  if (!is_numeric($raw)) {
    return '';
  }
  return number_format((float) $raw, 2, '.', '');
}

/**
 * Local readable path of the condominium logo, or NULL.
 *
 * Reads field_logo (image field, file_managed URI) and resolves it with
 * drupal_realpath(). NULL when there is no logo, the file is missing or not
 * readable, or its real MIME is not image/png or image/jpeg.
 *
 * @param object $condominium
 *
 * @return string|NULL
 */
function myapi_payment_receipt_pdf_logo_path($condominium) {
  $fid = myapi_payment_receipt_pdf_field($condominium, 'field_logo', 'fid');
  if ($fid === NULL || $fid === '' || (int) $fid <= 0) {
    return NULL;
  }

  $file = file_load((int) $fid);
  if (!$file || empty($file->uri)) {
    return NULL;
  }

  $path = drupal_realpath($file->uri);
  if ($path === FALSE || $path === NULL || $path === '') {
    return NULL;
  }
  // @ suppression: a malformed URI scheme or stream wrapper makes is_file()
  // emit a warning; a path we cannot stat is simply not a usable logo.
  if (!@is_file($path) || !@is_readable($path)) {
    return NULL;
  }

  $mime = myapi_payment_receipt_pdf_mime($path);
  if ($mime !== 'image/png' && $mime !== 'image/jpeg') {
    return NULL;
  }

  // A file can carry the right magic/MIME yet be a broken image (e.g. a
  // truncated PNG with a CRC error); require that it actually loads, so a
  // corrupt logo leaves a blank slot and never emits a warning.
  if (!myapi_payment_receipt_pdf_image_loadable($path, $mime)) {
    return NULL;
  }

  return $path;
}

/**
 * Local readable path of the CrespCord logo, or NULL.
 *
 * The logo of the managing company, the same one the fee mails carry. It is
 * versioned in the module (assets/crespcord-logo.jpg), so the receipt depends
 * neither on the network nor on a file uploaded to the site.
 *
 * @return string|NULL
 */
function myapi_payment_receipt_pdf_company_logo_path() {
  $path = dirname(__DIR__) . '/assets/crespcord-logo.jpg';

  return myapi_payment_receipt_pdf_drawable_logo($path) ? $path : NULL;
}

/**
 * Whether GD can actually decode the image (no warning, returns bool).
 */
function myapi_payment_receipt_pdf_image_loadable($path, $mime) {
  // A header-level sanity check first.
  if (@getimagesize($path) === FALSE) {
    return FALSE;
  }
  if (function_exists('imagecreatefrompng') && function_exists('imagecreatefromjpeg')) {
    $image = ($mime === 'image/png') ? @imagecreatefrompng($path) : @imagecreatefromjpeg($path);
    if ($image === FALSE) {
      return FALSE;
    }
    imagedestroy($image);
    return TRUE;
  }
  // No GD: header check is all we can do here; TCPDF re-checks on draw.
  return TRUE;
}

/**
 * Real MIME type of a file from its contents; '' on any failure.
 */
function myapi_payment_receipt_pdf_mime($path) {
  if (!function_exists('finfo_open')) {
    return '';
  }
  $finfo = @finfo_open(FILEINFO_MIME_TYPE);
  if ($finfo === FALSE) {
    return '';
  }
  $mime = @finfo_file($finfo, $path);
  finfo_close($finfo);
  return is_string($mime) ? $mime : '';
}


/* ------------------------------------------------------------------------- *
 * Drawing (SPEC 139). No database access here; TCPDF is loaded lazily,
 * inside myapi_payment_receipt_pdf_build(), and nowhere else.
 * ------------------------------------------------------------------------- */

/**
 * Entry point: data + drawing -> PDF bytes for a receipt id.
 *
 * @param int $receipt_id
 *
 * @return string  PDF bytes (starts with "%PDF-").
 */
function myapi_payment_receipt_pdf_render($receipt_id) {
  return myapi_payment_receipt_pdf_build(myapi_payment_receipt_pdf_data($receipt_id));
}

/**
 * Draws the receipt with TCPDF. Pure: no database access.
 *
 * A4 portrait, Spanish, single page. Missing optional text prints "S/N"; a
 * missing condominium or company logo is left out; nothing here throws for
 * absent data. TCPDF is loaded with require_once inside this function, from
 * drupal_get_path('module', 'myapi') . '/lib/tcpdf/tcpdf.php'.
 *
 * @param array $data
 *   The shape returned by myapi_payment_receipt_pdf_data().
 *
 * @return string  PDF bytes (starts with "%PDF-").
 */
function myapi_payment_receipt_pdf_build(array $data) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  // --- Normalize input (every text a string; absent -> '') ---------------
  $receipt = isset($data['receipt']) && is_array($data['receipt']) ? $data['receipt'] : [];
  $condominium = isset($data['condominium']) && is_array($data['condominium']) ? $data['condominium'] : [];
  $company = isset($data['company']) && is_array($data['company']) ? $data['company'] : [];
  $payer = isset($data['payer']) && is_array($data['payer']) ? $data['payer'] : [];
  $payment = isset($data['payment']) && is_array($data['payment']) ? $data['payment'] : [];

  $number = isset($receipt['number']) ? (int) $receipt['number'] : 0;
  $version = isset($receipt['version']) ? (int) $receipt['version'] : 1;
  $security_code = myapi_payment_receipt_pdf_text(isset($receipt['security_code']) ? $receipt['security_code'] : '');
  $barcode = myapi_payment_receipt_pdf_text(isset($receipt['barcode']) ? $receipt['barcode'] : '');
  $issued = myapi_payment_receipt_pdf_text(isset($receipt['issued']) ? $receipt['issued'] : '');
  $status = myapi_payment_receipt_pdf_text(isset($receipt['status']) ? $receipt['status'] : '');

  // --- Load TCPDF lazily -------------------------------------------------
  if (!defined('K_PATH_CACHE')) {
    define('K_PATH_CACHE', myapi_payment_receipt_pdf_temp_dir());
  }
  // A broken optional image (e.g. a corrupt logo) must not kill the document:
  // make TCPDF throw a catchable exception instead of calling die().
  if (!defined('K_TCPDF_THROW_EXCEPTION_ERROR')) {
    define('K_TCPDF_THROW_EXCEPTION_ERROR', TRUE);
  }
  // The vendored copy ships only DejaVu Sans; do not let TCPDF reach for the
  // trimmed-away base font 'helvetica'.
  if (!defined('PDF_FONT_NAME_MAIN')) {
    define('PDF_FONT_NAME_MAIN', 'dejavusans');
  }

  // TCPDF 6.11+ raises an E_USER_DEPRECATED "TCPDF is deprecated" from its
  // constructor; the move to tc-lib-pdf is a known, documented risk (SPEC 139),
  // not something to report on every receipt.
  if (!defined('TCPDF_SILENCE_DEPRECATION')) {
    define('TCPDF_SILENCE_DEPRECATION', TRUE);
  }

  require_once myapi_payment_receipt_pdf_tcpdf_path();

  if (!class_exists('MyapiReceiptPdf', FALSE)) {
    // TCPDF prints "Powered by TCPDF" in Close() when $tcpdflink is true; the
    // protected property has no setter in 6.x and the parent constructor
    // resets it to true, so the subclass clears it after construction. The
    // default header and footer are also switched off on the instance.
    class MyapiReceiptPdf extends TCPDF {

      public function __construct(...$arguments) {
        parent::__construct(...$arguments);
        // Conditionally-declared class: PHPStan cannot resolve $this here.
        // @phpstan-ignore-next-line class.notFound
        $this->tcpdflink = FALSE;
      }

    }
  }

  // Declared above at runtime once TCPDF is loaded; PHPStan can't see a
  // conditionally-declared class inside a function.
  // @phpstan-ignore-next-line class.notFound
  $pdf = new MyapiReceiptPdf('P', 'mm', 'A4', TRUE, 'UTF-8', FALSE, FALSE);
  $pdf->setPrintHeader(FALSE);
  $pdf->setPrintFooter(FALSE);
  $pdf->setAutoPageBreak(FALSE);
  $pdf->SetMargins(12, 12, 12);
  $pdf->SetTitle('Comprobante de pago ' . $number);
  $pdf->SetCreator('myapi');
  $pdf->SetFont('dejavusans', '', 10);

  $pdf->AddPage();
  // Positions below are absolute; no implicit padding inside cells.
  $pdf->setCellPaddings(0, 0, 0, 0);

  $c = myapi_payment_receipt_pdf_palette();
  $left = 15.0;
  $right = 195.0;
  $width = $right - $left;

  // Texts, every one already resolved to its printable form ('—' if empty).
  $t = function (array $source, $key) {
    return myapi_payment_receipt_pdf_or_dash(isset($source[$key]) ? $source[$key] : '');
  };
  $date = myapi_payment_receipt_pdf_text(isset($payment['date']) ? $payment['date'] : '');
  $amount = myapi_payment_receipt_pdf_text(isset($payment['amount']) ? $payment['amount'] : '');
  $first = myapi_payment_receipt_pdf_text(isset($payer['first_name']) ? $payer['first_name'] : '');
  $last = myapi_payment_receipt_pdf_text(isset($payer['last_name']) ? $payer['last_name'] : '');

  // --------------------------------------------------------------- top band
  $pdf->Rect(0, 0, 210, 2.2, 'F', [], $c['band']);
  $pdf->Rect(0, 2.2, 210, 0.8, 'F', [], $c['band_light']);

  // ------------------------------------------------- header left: condominium
  // Logo in a rounded light slot; without a (usable) logo there is no slot
  // and the condominium name takes its place.
  $logo_path = isset($condominium['logo_path']) ? $condominium['logo_path'] : NULL;
  $has_logo = myapi_payment_receipt_pdf_drawable_logo($logo_path);
  $head_y = 15.0;
  $name_x = $left;
  if ($has_logo) {
    $slot = 23.0;
    $pdf->RoundedRect($left, $head_y, $slot, $slot, 2, '1111', 'DF', ['width' => 0.2, 'color' => $c['border']], $c['fill']);
    try {
      // @ suppression: GD/TCPDF must not emit a warning for a broken image.
      // fitbox 'CM' keeps the aspect ratio, centred in the slot.
      @$pdf->Image($logo_path, $left + 1.5, $head_y + 1.5, $slot - 3, $slot - 3, '', '', '', TRUE, 300, '', FALSE, FALSE, 0, 'CM', FALSE, FALSE);
    }
    catch (Exception $e) {
      // Corrupt/unreadable image: leave the slot empty, do not fail.
    }
    catch (Throwable $e) {
      // PHP 8 TypeError from GD on a broken file: leave the slot empty.
    }
    $name_x = $left + $slot + 5;
  }
  $name_w = 132.0 - $name_x;

  $pdf->SetTextColorArray($c['ink']);
  $pdf->SetFont('dejavusans', 'B', 13);
  $name = $t($condominium, 'name');
  $name_lines = min(2, max(1, $pdf->getNumLines($name, $name_w)));
  $pdf->MultiCell($name_w, 6, $name, 0, 'L', FALSE, 1, $name_x, $head_y + 1, TRUE, 0, FALSE, TRUE, 6 * $name_lines, 'T', FALSE);
  $cy = $head_y + 1 + 6 * $name_lines + 0.5;

  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetFont('dejavusans', '', 7);
  $pdf->MultiCell($name_w, 3.6, 'RUC: ' . $t($condominium, 'ruc') . '  ·  Tel.: ' . $t($condominium, 'phone'), 0, 'L', FALSE, 1, $name_x, $cy, TRUE, 0, FALSE, TRUE, 3.6, 'T', FALSE);
  $pdf->MultiCell($name_w, 3.6, 'Dirección: ' . $t($condominium, 'address'), 0, 'L', FALSE, 1, $name_x, $cy + 3.8, TRUE, 0, FALSE, TRUE, 7.2, 'T', FALSE);

  // ------------------------------------------------- header right: company
  // The CrespCord logo in the top right corner, with the number below it. It
  // pushes the number, the card and the tables down; without a usable logo
  // nothing moves.
  $company_logo = isset($company['logo_path']) ? $company['logo_path'] : NULL;
  $shift = 0.0;
  if (myapi_payment_receipt_pdf_drawable_logo($company_logo)) {
    $logo_w = 27.0;
    try {
      // Same @ and fitbox as the condominium logo; 'RM' aligns it right.
      @$pdf->Image($company_logo, $right - $logo_w, 11, $logo_w, 16, '', '', '', TRUE, 300, '', FALSE, FALSE, 0, 'RM', FALSE, FALSE);
      $shift = 16.0;
    }
    catch (Throwable $e) {
      // An image TCPDF cannot draw is left out, do not fail.
    }
  }

  // ------------------------------------------------- header right: number
  $rw = 60.0;
  $rx = $right - $rw;
  $number_y = $head_y + $shift;
  myapi_payment_receipt_pdf_caps($pdf, $rx, $number_y, $rw, 'COMPROBANTE DE PAGO', 'R', $c['ink_soft']);

  $pdf->SetTextColorArray($c['ink']);
  $pdf->SetFont('dejavusans', 'B', 16);
  $pdf->SetXY($rx, $number_y + 4);
  $pdf->Cell($rw, 8, 'N.º ' . myapi_payment_receipt_number_label($number), 0, 1, 'R');

  $period = myapi_payment_receipt_pdf_text(isset($payment['period']) ? $payment['period'] : '');
  myapi_payment_receipt_pdf_label_value_right($pdf, $rx, $number_y + 13, $rw, 'Período: ', myapi_payment_receipt_pdf_or_dash($period), $c);
  if ($version >= 2) {
    myapi_payment_receipt_pdf_label_value_right($pdf, $rx, $number_y + 17, $rw, 'Versión: ', (string) $version, $c);
  }

  // ------------------------------------------------------------ amount card
  $card_y = 46.0 + $shift;
  $card_h = 34.0;
  $split = 100.0;
  $pdf->RoundedRect($left, $card_y, $width, $card_h, 2.5, '1111', 'D', ['width' => 0.25, 'color' => $c['border']]);
  // Left half filled, rounded on the outer corners only.
  $pdf->RoundedRect($left, $card_y, $split, $card_h, 2.5, '1001', 'F', [], $c['fill']);
  $pdf->Line($left + $split, $card_y, $left + $split, $card_y + $card_h, ['width' => 0.25, 'color' => $c['border']]);

  myapi_payment_receipt_pdf_caps($pdf, $left + 7, $card_y + 7, 80, 'VALOR PAGADO', 'L', $c['ink_soft']);
  $pdf->SetTextColorArray($c['ink']);
  $pdf->SetFont('dejavusans', 'B', 24);
  $pdf->SetXY($left + 7, $card_y + 11.5);
  $pdf->Cell($split - 14, 11, $amount === '' ? '—' : '$' . $amount, 0, 1, 'L');
  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetFont('dejavusans', '', 7);
  $words = myapi_payment_receipt_pdf_amount_words($amount);
  $pdf->MultiCell($split - 14, 3.6, $words === '' ? '—' : $words, 0, 'L', FALSE, 1, $left + 7, $card_y + 24.5, TRUE, 0, FALSE, TRUE, 7.2, 'T', FALSE);

  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetFont('dejavusans', '', 7);
  $pdf->SetXY($left + $split + 7, $card_y + 12.5);
  $pdf->Cell(60, 4, 'Fecha de pago', 0, 1, 'L');
  $pdf->SetTextColorArray($c['text']);
  $pdf->SetFont('dejavusans', 'B', 9);
  $pdf->SetXY($left + $split + 7, $card_y + 16.5);
  $pdf->Cell(60, 5, myapi_payment_receipt_pdf_or_dash(myapi_payment_receipt_pdf_date_short($date)), 0, 1, 'L');

  // ------------------------------------------------------- the two tables
  $col_gap = 8.0;
  $col_w = ($width - $col_gap) / 2;
  $table_y = 91.0 + $shift;
  $owner_rows = [
    ['Nombre', myapi_payment_receipt_pdf_or_dash(trim($first . ' ' . $last))],
    ['Identificación', $t($payer, 'document_number')],
    ['Teléfono', $t($payer, 'phone')],
    ['Email', $t($payer, 'email')],
    ['Dirección', $t($payer, 'address')],
  ];
  $transaction_rows = [
    ['Forma de pago', $t($payment, 'method')],
    ['Banco', $t($payment, 'bank')],
    ['Referencia', $t($payment, 'reference')],
    ['Fecha de pago', myapi_payment_receipt_pdf_or_dash(myapi_payment_receipt_pdf_date_numeric($date))],
    ['Código del comprobante', myapi_payment_receipt_pdf_or_dash($barcode)],
  ];
  // payment.detail is collected in $data but not printed.
  myapi_payment_receipt_pdf_table($pdf, $left, $table_y, $col_w, 'DATOS DEL PROPIETARIO', $owner_rows, $c);
  myapi_payment_receipt_pdf_table($pdf, $left + $col_w + $col_gap, $table_y, $col_w, 'DATOS DE LA TRANSACCIÓN', $transaction_rows, $c);

  // ------------------------------------------------------------------ footer
  $foot_y = 244.0;
  $pdf->Line($left, $foot_y, $right, $foot_y, ['width' => 0.25, 'color' => $c['line']]);

  // QR of the public verification URL of the security code (SPEC 147), level
  // M. Neither the code nor the address is printed as text.
  $qr_size = 22.0;
  $qr_y = $foot_y + 6;
  $qr_content = myapi_payment_receipt_pdf_qr_content($security_code);
  if ($qr_content !== '') {
    try {
      $pdf->write2DBarcode($qr_content, 'QRCODE,M', $left, $qr_y, $qr_size, $qr_size, ['fgcolor' => $c['text']], 'N');
    }
    catch (Exception $e) {
      // A QR that cannot be drawn must not fail the whole document.
    }
  }
  $pdf->SetTextColorArray($c['text']);
  $pdf->SetFont('dejavusans', 'B', 8);
  $pdf->SetXY($left + $qr_size + 5, $qr_y + 4);
  $pdf->Cell(70, 4, 'Verifique este comprobante', 0, 1, 'L');
  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetFont('dejavusans', '', 7);
  $pdf->MultiCell(62, 3.6, 'Escanee el código QR para confirmar su autenticidad.', 0, 'L', FALSE, 1, $left + $qr_size + 5, $qr_y + 9, TRUE, 0, FALSE, TRUE, 7.2, 'T', FALSE);

  // Code128 of "{condominium_nid}-{number}", value spaced out below it.
  $bar_w = 52.0;
  $bar_x = $right - $bar_w;
  $bar_y = $qr_y + 3;
  if ($barcode !== '') {
    try {
      $pdf->write1DBarcode($barcode, 'C128', $bar_x, $bar_y, $bar_w, 10, 0.4, ['position' => '', 'stretch' => TRUE, 'border' => FALSE, 'padding' => 0, 'fgcolor' => $c['text'], 'bgcolor' => FALSE, 'text' => FALSE], 'N');
    }
    catch (Exception $e) {
      // A barcode that cannot be drawn must not fail the whole document.
    }
  }
  $pdf->SetTextColorArray($c['text']);
  $pdf->SetFont('dejavusans', '', 7);
  $pdf->setFontSpacing(0.6);
  $pdf->SetXY($bar_x, $bar_y + 11);
  $pdf->Cell($bar_w, 4, myapi_payment_receipt_pdf_or_dash($barcode), 0, 1, 'C');
  $pdf->setFontSpacing(0);

  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetFont('dejavusans', '', 6.5);
  $pdf->SetXY($left, 280);
  // The issue date goes here (SPEC 147): it is the date the verification page
  // shows, so the paper carries it too. Without it the line reads as before.
  $pdf->Cell($width, 4, 'Comprobante generado electrónicamente' . ($issued === '' ? '' : ' el ' . $issued) . ' · Conserve este documento como respaldo de su pago.', 0, 1, 'C');

  // -------------------------------------------------------------- watermark
  // Last, so it sits on top of everything else (SPEC 145).
  if ($status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED) {
    myapi_payment_receipt_pdf_watermark($pdf, 'ANULADO');
  }

  return $pdf->Output('comprobante.pdf', 'S');
}

/**
 * What the QR of a receipt encodes: its public verification URL (SPEC 147).
 *
 * Until SPEC 147 the QR carried the raw security code, which a phone camera
 * shows as a text that leads nowhere. Receipts issued before keep that QR and
 * are verified by typing the code into the page.
 *
 * @param string $security_code
 *   The security code of the receipt version.
 *
 * @return string
 *   {base}/verificar/{security_code}, or '' for an empty code: no QR is drawn.
 */
function myapi_payment_receipt_pdf_qr_content($security_code) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  return myapi_payment_receipt_verify_url(myapi_payment_receipt_pdf_text($security_code));
}

/**
 * Draws a diagonal, translucent red watermark centred on the page.
 *
 * TCPDF only (StartTransform, Rotate, setAlpha). The rest of the document is
 * left untouched: the transform and the alpha are scoped to the watermark.
 *
 * @param object $pdf
 *   The TCPDF instance, with a page already added.
 * @param string $text
 *   Watermark text, e.g. "ANULADO".
 */
function myapi_payment_receipt_pdf_watermark($pdf, $text) {
  $center_x = $pdf->getPageWidth() / 2;
  $center_y = $pdf->getPageHeight() / 2;
  $height = 40.0;

  $pdf->StartTransform();
  $pdf->Rotate(45, $center_x, $center_y);
  $pdf->setAlpha(0.28);
  $pdf->SetTextColorArray([200, 30, 30]);
  $pdf->SetFont('dejavusans', 'B', 96);
  $text_width = $pdf->GetStringWidth($text) + 2;
  $pdf->SetXY($center_x - $text_width / 2, $center_y - $height / 2);
  $pdf->Cell($text_width, $height, $text, 0, 0, 'C', FALSE, '', 0, FALSE, 'T', 'M');
  $pdf->StopTransform();
  $pdf->setAlpha(1);
}

/**
 * Colours of the template (RGB).
 */
function myapi_payment_receipt_pdf_palette() {
  return [
    'band'       => [110, 98, 86],
    'band_light' => [190, 185, 178],
    'ink'        => [84, 70, 57],
    'ink_soft'   => [92, 84, 76],
    'text'       => [45, 45, 45],
    'muted'      => [110, 106, 101],
    'line'       => [222, 218, 212],
    'border'     => [220, 216, 210],
    'fill'       => [242, 240, 236],
  ];
}

/**
 * Small, bold, letter-spaced heading ("COMPROBANTE DE PAGO", "VALOR PAGADO").
 */
function myapi_payment_receipt_pdf_caps($pdf, $x, $y, $w, $text, $align, array $color) {
  $pdf->SetTextColorArray($color);
  $pdf->SetFont('dejavusans', 'B', 6.5);
  $pdf->setFontSpacing(0.35);
  $pdf->SetXY($x, $y);
  $pdf->Cell($w, 4, $text, 0, 1, $align);
  $pdf->setFontSpacing(0);
}

/**
 * Right-aligned "Label: **value**" line (header right).
 */
function myapi_payment_receipt_pdf_label_value_right($pdf, $x, $y, $w, $label, $value, array $c) {
  $pdf->SetFont('dejavusans', 'B', 7.5);
  $value_w = $pdf->GetStringWidth($value) + 0.5;
  $pdf->SetTextColorArray($c['text']);
  $pdf->SetXY($x + $w - $value_w, $y);
  $pdf->Cell($value_w, 4, $value, 0, 0, 'R');
  $pdf->SetFont('dejavusans', '', 7.5);
  $label_w = $pdf->GetStringWidth($label);
  $pdf->SetTextColorArray($c['muted']);
  $pdf->SetXY($x + $w - $value_w - $label_w, $y);
  $pdf->Cell($label_w, 4, $label, 0, 0, 'L');
}

/**
 * A titled table of "label ........ value" rows with thin separators.
 *
 * Values are right-aligned plain text, up to 2 lines; the excess is cut.
 *
 * @return float  y below the last separator.
 */
function myapi_payment_receipt_pdf_table($pdf, $x, $y, $w, $title, array $rows, array $c) {
  myapi_payment_receipt_pdf_caps($pdf, $x, $y, $w, $title, 'L', $c['ink_soft']);
  $y += 6.0;
  $label_w = 34.0;
  $value_w = $w - $label_w;
  $lh = 3.6;
  foreach ($rows as $row) {
    [$label, $value] = $row;
    $pdf->SetFont('dejavusans', '', 8);
    $lines = min(2, max(1, $pdf->getNumLines($value, $value_w)));
    $row_h = max(10.0, 6.4 + $lh * $lines);

    $pdf->SetTextColorArray($c['muted']);
    $pdf->SetXY($x, $y + 3.2);
    $pdf->Cell($label_w, $lh, $label, 0, 0, 'L', FALSE, '', 0, FALSE, 'T', 'T');
    $pdf->SetTextColorArray($c['text']);
    $pdf->MultiCell($value_w, $lh, $value, 0, 'R', FALSE, 1, $x + $label_w, $y + 3.2, TRUE, 0, FALSE, TRUE, $lh * $lines, 'T', FALSE);

    $y += $row_h;
    $pdf->Line($x, $y, $x + $w, $y, ['width' => 0.2, 'color' => $c['line']]);
  }
  return $y;
}

/**
 * Printable text: '—' for empty/whitespace-only text; otherwise the string.
 */
function myapi_payment_receipt_pdf_or_dash($value) {
  $value = myapi_payment_receipt_pdf_text($value);
  return myapi_payment_receipt_pdf_blank($value) ? '—' : $value;
}

/**
 * "2026-11-06" -> "06 nov. 2026"; '' for no date.
 */
function myapi_payment_receipt_pdf_date_short($date) {
  if (!is_string($date) || strlen($date) !== 10) {
    return '';
  }
  $months = [1 => 'ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sept.', 'oct.', 'nov.', 'dic.'];
  $month = (int) substr($date, 5, 2);
  if (!isset($months[$month])) {
    return '';
  }
  return substr($date, 8, 2) . ' ' . $months[$month] . ' ' . substr($date, 0, 4);
}

/**
 * "2026-11-06" -> "06/11/2026"; '' for no date.
 */
function myapi_payment_receipt_pdf_date_numeric($date) {
  if (!is_string($date) || strlen($date) !== 10) {
    return '';
  }
  return substr($date, 8, 2) . '/' . substr($date, 5, 2) . '/' . substr($date, 0, 4);
}

/**
 * Amount in Spanish words: "213.70" -> "Doscientos trece dólares con 70/100 (USD)".
 *
 * '' when the amount is empty or not a non-negative number below one billion.
 */
function myapi_payment_receipt_pdf_amount_words($amount) {
  if (!is_string($amount) || !preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
    return '';
  }
  $parts = explode('.', $amount);
  $integer = (int) $parts[0];
  $cents = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';
  if ($integer >= 1000000000) {
    return '';
  }

  $millions = intdiv($integer, 1000000);
  $thousands = intdiv($integer % 1000000, 1000);
  $rest = $integer % 1000;

  $words = [];
  if ($integer === 0) {
    $words[] = 'cero';
  }
  if ($millions > 0) {
    $words[] = $millions === 1 ? 'un millón' : myapi_payment_receipt_pdf_words_below_1000($millions) . ' millones';
  }
  if ($thousands > 0) {
    $words[] = $thousands === 1 ? 'mil' : myapi_payment_receipt_pdf_words_below_1000($thousands) . ' mil';
  }
  if ($rest > 0) {
    $words[] = myapi_payment_receipt_pdf_words_below_1000($rest);
  }

  if ($integer === 1) {
    $currency = 'dólar';
  }
  elseif ($millions > 0 && $thousands === 0 && $rest === 0) {
    $currency = 'de dólares';
  }
  else {
    $currency = 'dólares';
  }

  return ucfirst(implode(' ', $words)) . ' ' . $currency . ' con ' . $cents . '/100 (USD)';
}

/**
 * 1..999 in Spanish words, apocopated before a noun ("un", "veintiún").
 */
function myapi_payment_receipt_pdf_words_below_1000($n) {
  $units = [
    '', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
    'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve',
    'veinte', 'veintiún', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
  ];
  $tens = [3 => 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
  $hundreds = [1 => 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];

  if ($n === 100) {
    return 'cien';
  }
  $words = [];
  $h = intdiv($n, 100);
  $r = $n % 100;
  if ($h > 0) {
    $words[] = $hundreds[$h];
  }
  if ($r > 0) {
    $words[] = $r < 30 ? $units[$r] : $tens[intdiv($r, 10)] . ($r % 10 ? ' y ' . $units[$r % 10] : '');
  }
  return implode(' ', $words);
}

/**
 * Whether a logo path can be handed to TCPDF safely (re-checked defensively).
 */
function myapi_payment_receipt_pdf_drawable_logo($path) {
  if ($path === NULL || !is_string($path) || $path === '') {
    return FALSE;
  }
  if (!@is_file($path) || !@is_readable($path)) {
    return FALSE;
  }
  $info = @getimagesize($path);
  if ($info === FALSE) {
    return FALSE;
  }
  if (!isset($info['mime']) || !in_array($info['mime'], ['image/png', 'image/jpeg'], TRUE)) {
    return FALSE;
  }
  return myapi_payment_receipt_pdf_image_loadable($path, $info['mime']);
}

/**
 * K_PATH_CACHE: Drupal's temp directory, always with a trailing slash.
 *
 * TCPDF builds temp file names as K_PATH_CACHE . '__tcpdf_...' (e.g. the
 * alpha masks of a transparent PNG logo), so without the slash "/tmp" would
 * become "/tmp__tcpdf_..." in the filesystem root. TCPDF only adds the slash
 * itself when it defines the constant, not when we do.
 */
function myapi_payment_receipt_pdf_temp_dir() {
  $dir = function_exists('file_directory_temp') ? file_directory_temp() : sys_get_temp_dir();
  if ($dir === NULL || $dir === '' || $dir === FALSE) {
    $dir = sys_get_temp_dir();
  }
  return rtrim((string) $dir, '/') . '/';
}

/**
 * Absolute path to vendored tcpdf.php.
 *
 * Preferred source is drupal_get_path('module', 'myapi') as the spec states;
 * falls back to this include's own location so the file also loads outside a
 * bootstrapped Drupal site (unit tests).
 *
 * A missing library throws here instead of being left to require_once: PHP
 * would log a Warning before its own Error, and the receipt's last_error
 * would carry PHP's wording instead of ours (SPEC 149).
 *
 * @param array|null $candidates
 *   Paths to try, in order. NULL for the two real locations; a test passes
 *   its own.
 *
 * @return string
 *
 * @throws RuntimeException
 *   When tcpdf.php is in none of the candidates.
 */
function myapi_payment_receipt_pdf_tcpdf_path(?array $candidates = NULL) {
  if ($candidates === NULL) {
    $candidates = [];
    if (function_exists('drupal_get_path')) {
      $module_path = drupal_get_path('module', 'myapi');
      if (is_string($module_path) && $module_path !== '') {
        $candidates[] = $module_path . '/lib/tcpdf/tcpdf.php';
      }
    }
    $candidates[] = __DIR__ . '/../lib/tcpdf/tcpdf.php';
  }

  foreach ($candidates as $candidate) {
    if (@is_file($candidate)) {
      return $candidate;
    }
  }

  throw new RuntimeException('The TCPDF library was not found at ' . implode(' or ', $candidates) . '.');
}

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
 *       'security_code' => string (raw, goes in the QR),
 *       'barcode' => string "{condominium_nid}-{number}",
 *     ],
 *     'condominium' => [
 *       'name' => string, 'ruc' => string, 'phone' => string,
 *       'address' => string, 'logo_path' => string|NULL (local readable path),
 *     ],
 *     'payer' => [
 *       'first_name' => string, 'last_name' => string,
 *       'document_number' => string, 'email' => string,
 *       'address' => string, 'phone' => string,
 *     ],
 *     'payment' => [
 *       'date' => string (YYYY-MM-DD, '' if none),
 *       'period' => string ("Julio del 2026", '' if no date),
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
  $receipt_id = (int) $receipt_id;

  $receipt = db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('id', $receipt_id)
    ->execute()
    ->fetchObject();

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
    ],
    'condominium' => $condominium_data,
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
 * Payment period in Spanish: "Julio del 2026". '' when no valid date.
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
  return myapi_payment_receipt_pdf_spanish_month($month) . ' del ' . $year;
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

  return $path;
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

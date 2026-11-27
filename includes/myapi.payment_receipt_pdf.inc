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

  // A file can carry the right magic/MIME yet be a broken image (e.g. a
  // truncated PNG with a CRC error); require that it actually loads, so a
  // corrupt logo leaves a blank slot and never emits a warning.
  if (!myapi_payment_receipt_pdf_image_loadable($path, $mime)) {
    return NULL;
  }

  return $path;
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
 * missing condominium logo leaves a blank slot; nothing here throws for
 * absent data. TCPDF is loaded with require_once inside this function, from
 * drupal_get_path('module', 'myapi') . '/lib/tcpdf/tcpdf.php'.
 *
 * @param array $data
 *   The shape returned by myapi_payment_receipt_pdf_data().
 *
 * @return string  PDF bytes (starts with "%PDF-").
 */
function myapi_payment_receipt_pdf_build(array $data) {
  // --- Normalize input (every text a string; absent -> '') ---------------
  $receipt = isset($data['receipt']) && is_array($data['receipt']) ? $data['receipt'] : [];
  $condominium = isset($data['condominium']) && is_array($data['condominium']) ? $data['condominium'] : [];
  $payer = isset($data['payer']) && is_array($data['payer']) ? $data['payer'] : [];
  $payment = isset($data['payment']) && is_array($data['payment']) ? $data['payment'] : [];

  $number = isset($receipt['number']) ? (int) $receipt['number'] : 0;
  $version = isset($receipt['version']) ? (int) $receipt['version'] : 1;
  $security_code = myapi_payment_receipt_pdf_text(isset($receipt['security_code']) ? $receipt['security_code'] : '');
  $barcode = myapi_payment_receipt_pdf_text(isset($receipt['barcode']) ? $receipt['barcode'] : '');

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

  // PDF metadata also records these; keep the exact strings.
  $pdf->AddPage();

  // ------------------------------------------------------------------ QR
  // Security code, raw 20 chars, QR error-correction level M.
  $qr_size = 30.0;
  $qr_x = 12.0;
  $qr_y = 44.0;
  if ($security_code !== '') {
    try {
      $pdf->write2DBarcode($security_code, 'QRCODE,M', $qr_x, $qr_y, $qr_size, $qr_size, [], 'N');
    }
    catch (Exception $e) {
      // A QR that cannot be drawn must not fail the whole document.
    }
  }
  $pdf->SetFont('dejavusans', '', 8);
  $pdf->SetXY($qr_x, $qr_y + $qr_size + 1);
  $pdf->Cell($qr_size + 12, 4, 'Código de seguridad', 0, 1, 'L');
  // Grouped in 4 for manual reading: K7M2-XXXX-XXXX-XXXX-XXXX.
  $grouped = trim(chunk_split($security_code, 4, '-'), '-');
  $pdf->SetX($qr_x);
  $pdf->Cell($qr_size + 12, 4, myapi_payment_receipt_pdf_sn($grouped), 0, 1, 'L');

  // ------------------------------------------------------------- logo
  // Reserved slot; a condominium without a logo leaves it blank.
  $logo_path = isset($condominium['logo_path']) ? $condominium['logo_path'] : NULL;
  if (myapi_payment_receipt_pdf_drawable_logo($logo_path)) {
    try {
      // @ suppression: GD/TCPDF must not emit a warning for a broken image.
      @$pdf->Image($logo_path, 12, 12, 46, 20, '', '', 'T', TRUE, 150, '', FALSE, FALSE, 0, FALSE, FALSE, FALSE);
    }
    catch (Exception $e) {
      // Corrupt/unreadable image: leave the slot blank, do not fail.
    }
    catch (Throwable $e) {
      // PHP 8 TypeError from GD on a broken file: leave the slot blank.
    }
  }

  // ----------------------------------------------------------- header right
  $rx = 108.0;
  $rw = 90.0;
  $pdf->SetFont('dejavusans', 'B', 15);
  $pdf->SetXY($rx, 12);
  $pdf->Cell($rw, 8, 'COMPROBANTE DE PAGO', 0, 1, 'L');

  $pdf->SetFont('dejavusans', '', 10);
  $pdf->SetXY($rx, 22);
  $pdf->Cell($rw, 6, myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['period']) ? $payment['period'] : '')), 0, 1, 'L');

  $pdf->SetXY($rx, 29);
  $pdf->Cell($rw, 6, 'Número: ' . $number, 0, 1, 'L');

  $y = 35.0;
  if ($version >= 2) {
    $pdf->SetXY($rx, $y);
    $pdf->Cell($rw, 6, 'Versión ' . $version, 0, 1, 'L');
    $y += 6;
  }

  // Code128 barcode of "{condominium_nid}-{number}", with caption.
  $bar_y = max($y + 2, 44.0);
  if ($barcode !== '') {
    try {
      $pdf->write1DBarcode($barcode, 'C128', $rx, $bar_y, $rw, 14, 0.4, ['position' => '', 'border' => FALSE, 'padding' => 1, 'fgcolor' => [0, 0, 0], 'bgcolor' => FALSE, 'text' => FALSE], 'N');
    }
    catch (Exception $e) {
      // A barcode that cannot be drawn must not fail the whole document.
    }
  }
  $pdf->SetFont('dejavusans', '', 8);
  $pdf->SetXY($rx, $bar_y + 15);
  $pdf->Cell($rw, 4, 'Código de barras del número de comprobante', 0, 1, 'L');
  $pdf->SetXY($rx, $bar_y + 19);
  $pdf->Cell($rw, 4, myapi_payment_receipt_pdf_sn($barcode), 0, 1, 'L');

  // ---------------------------------------------------------------- blocks
  $pdf->SetFont('dejavusans', '', 10);
  $y = 86.0;
  $x = 12.0;
  $w = 186.0;

  // Condominio.
  $y = myapi_payment_receipt_pdf_section_title($pdf, 'CONDOMINIO', $x, $y, $w);
  $name = myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($condominium['name']) ? $condominium['name'] : ''));
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Nombre', $name, 8.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'RUC', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($condominium['ruc']) ? $condominium['ruc'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Teléfono', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($condominium['phone']) ? $condominium['phone'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Dirección', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($condominium['address']) ? $condominium['address'] : '')), 10.0, 24.0);
  $y += 4;

  // Pagador.
  $y = myapi_payment_receipt_pdf_section_title($pdf, 'PAGADOR', $x, $y, $w);
  $first = myapi_payment_receipt_pdf_text(isset($payer['first_name']) ? $payer['first_name'] : '');
  $last = myapi_payment_receipt_pdf_text(isset($payer['last_name']) ? $payer['last_name'] : '');
  $contacto = trim($first . ' ' . $last);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Contacto', myapi_payment_receipt_pdf_sn($contacto), 8.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Teléfono', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payer['phone']) ? $payer['phone'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Dirección', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payer['address']) ? $payer['address'] : '')), 10.0, 24.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Identificación', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payer['document_number']) ? $payer['document_number'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Email', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payer['email']) ? $payer['email'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Fecha de pago', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['date']) ? $payment['date'] : '')), 6.0);
  $y += 4;

  // Pago.
  $y = myapi_payment_receipt_pdf_section_title($pdf, 'PAGO', $x, $y, $w);
  $amount = myapi_payment_receipt_pdf_text(isset($payment['amount']) ? $payment['amount'] : '');
  $amount_text = $amount === '' ? 'S/N' : '$ ' . $amount;
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Valor', $amount_text, 8.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Forma de pago', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['method']) ? $payment['method'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Banco', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['bank']) ? $payment['bank'] : '')), 6.0);
  $y = myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, 'Referencia', myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['reference']) ? $payment['reference'] : '')), 6.0);
  // Detalle: multiline, capped height, excess truncated; never a 2nd page.
  $detail = myapi_payment_receipt_pdf_sn(myapi_payment_receipt_pdf_text(isset($payment['detail']) ? $payment['detail'] : ''));
  $pdf->SetXY($x, $y);
  $pdf->writeHTMLCell($w, 0, $x, $y, '<b>Detalle:</b>', 0, 1, FALSE, TRUE, 'L', TRUE);
  $y = $pdf->GetY();
  $pdf->SetFont('dejavusans', '', 10);
  $pdf->SetXY($x, $y);
  // Keep detail inside the page: cap its box height.
  $maxh = max(10.0, 280.0 - $y);
  // Plain-text cell (ishtml FALSE): the value goes raw, never HTML-escaped.
  $pdf->MultiCell($w, 5, $detail, 0, 'L', FALSE, 1, $x, $y, TRUE, 0, FALSE, TRUE, $maxh, 'T', FALSE);

  return $pdf->Output('comprobante.pdf', 'S');
}

/**
 * Section title row.
 *
 * @return float  New y position.
 */
function myapi_payment_receipt_pdf_section_title($pdf, $title, $x, $y, $w) {
  $pdf->SetFont('dejavusans', 'B', 11);
  $pdf->SetXY($x, $y);
  $pdf->Cell($w, 6, $title, 0, 1, 'L');
  $pdf->SetFont('dejavusans', '', 10);
  return $y + 6;
}

/**
 * One "Label: value" row using writeHTMLCell with a bold label; value escaped.
 *
 * @param float $h  Base row height.
 * @param float $maxh  Cap on total cell height; excess truncated.
 *
 * @return float  New y position.
 */
function myapi_payment_receipt_pdf_row($pdf, $x, $y, $w, $label, $value, $h, $maxh = 0.0) {
  $html = '<b>' . myapi_payment_receipt_pdf_esc($label) . ':</b> ' . myapi_payment_receipt_pdf_esc($value);
  $pdf->SetXY($x, $y);
  $pdf->writeHTMLCell($w, $h, $x, $y, $html, 0, 1, FALSE, TRUE, 'L', TRUE);
  $new_y = $pdf->GetY();
  // writeHTMLCell advances past the cell; clamp so a long value cannot push
  // following blocks off the single page.
  if ($maxh > 0 && $new_y > $y + $maxh) {
    $new_y = $y + $maxh;
  }
  return $new_y;
}

/**
 * "S/N" for empty/whitespace-only text; otherwise the string.
 */
function myapi_payment_receipt_pdf_sn($value) {
  $value = myapi_payment_receipt_pdf_text($value);
  return myapi_payment_receipt_pdf_blank($value) ? 'S/N' : $value;
}

/**
 * HTML-escape a value for use inside writeHTMLCell.
 */
function myapi_payment_receipt_pdf_esc($value) {
  return htmlspecialchars(myapi_payment_receipt_pdf_text($value), ENT_QUOTES, 'UTF-8');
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
 */
function myapi_payment_receipt_pdf_tcpdf_path() {
  $candidates = [];
  if (function_exists('drupal_get_path')) {
    $module_path = drupal_get_path('module', 'myapi');
    if (is_string($module_path) && $module_path !== '') {
      $candidates[] = $module_path . '/lib/tcpdf/tcpdf.php';
    }
  }
  $candidates[] = __DIR__ . '/../lib/tcpdf/tcpdf.php';

  foreach ($candidates as $candidate) {
    if (@is_file($candidate)) {
      return $candidate;
    }
  }
  // Return the canonical location anyway; require_once will report it.
  return end($candidates);
}

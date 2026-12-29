<?php

/**
 * @file
 * Shared model helpers for payment receipts (SPEC 138).
 *
 * A payment receipt is an INTERNAL document, one per verified payment. It has
 * nothing to do with the SRI (no access key, no XML, no 001-001-... format) and
 * nothing to do with the monthly 'recibo' that GET /api/v1/units/%/receipts
 * exposes: that one is the statement of account, this one is the proof of a
 * single payment.
 *
 * This file holds what both the emission code and the unit tests need: the
 * status catalogue of the two tables and the security code generator. The
 * number reservation lives here too, next to the table it locks, because the
 * two halves of "one receipt, one number" must not drift apart.
 */

/**
 * Billing data state: the row the receipt uses. At most one per user and unit.
 */
define('MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE', 'active');

/**
 * Billing data state: saved but not selected. Can be edited and activated
 * (SPEC 142).
 */
define('MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE', 'inactive');

/**
 * Billing data state: deleted by the user (SPEC 142). Never listed, edited or
 * activated, but the row stays so the receipts that point at it keep
 * resolving.
 */
define('MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED', 'deleted');

/**
 * Receipt state: the row exists but the PDF has not been produced yet.
 */
define('MYAPI_PAYMENT_RECEIPT_STATUS_PENDING', 'pending');

/**
 * Receipt state: the PDF was produced and stored.
 */
define('MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED', 'generated');

/**
 * Receipt state: the PDF could not be produced. The number is kept so a retry
 * reuses it.
 */
define('MYAPI_PAYMENT_RECEIPT_STATUS_FAILED', 'failed');

/**
 * Receipt state: the receipt was voided on purpose. Its security code no
 * longer verifies.
 */
define('MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED', 'voided');

/**
 * Receipt state: a newer version of the same payment replaced this one. All
 * versions share the number; this one keeps its own security code so a scanned
 * old PDF can be recognised as superseded.
 */
define('MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED', 'superseded');

/**
 * State of the last receipt mail, stored in mail_status (SPEC 150).
 *
 * QUEUED: enqueued, no outcome yet. SENT: the mail system accepted it.
 * FAILED: dropped after the attempts of the mail queue. SKIPPED: there was no
 * valid address, so nothing was enqueued. CANCELLED: the receipt was voided
 * before the mail left (SPEC 145). SENT, FAILED and CANCELLED are the values
 * the mail queue reports, MYAPI_MAIL_RESULT_*.
 *
 * They live here, with the receipt statuses, because the back office labels
 * them without loading the emission code.
 */
define('MYAPI_PAYMENT_RECEIPT_MAIL_QUEUED', 'queued');
define('MYAPI_PAYMENT_RECEIPT_MAIL_SENT', 'sent');
define('MYAPI_PAYMENT_RECEIPT_MAIL_FAILED', 'failed');
define('MYAPI_PAYMENT_RECEIPT_MAIL_SKIPPED', 'skipped');
define('MYAPI_PAYMENT_RECEIPT_MAIL_CANCELLED', 'cancelled');

/**
 * Directory of the receipt PDFs, under the private stream wrapper.
 *
 * Not private://comprobantes_pago: that folder holds the images residents
 * upload with their payments.
 *
 * Declared here, with the model, and not in the emission include (SPEC 143):
 * the emission writes under it and the file download hook recognises the
 * receipts by it, and a second literal would let the two drift apart without
 * anything failing.
 */
define('MYAPI_PAYMENT_RECEIPT_DIRECTORY', 'private://payment_receipts');

/**
 * Length of the security code, in characters.
 *
 * 20 Base32 symbols are 100 bits: enough that a collision is not a practical
 * concern, and short enough that the barcode stays readable.
 */
define('MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH', 20);

/**
 * The 32 symbols of the security code, without 0, O, 1 and I.
 *
 * Removing the four look-alikes is what makes the printed code readable by a
 * person and by an OCR; the cost is none, because 32 is still a power of two.
 */
define('MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET', '23456789ABCDEFGHJKLMNPQRSTUVWXYZ');

/**
 * Default base of the public verification URL printed in the QR (SPEC 147).
 *
 * The production domain, without a trailing slash. The variable
 * myapi_receipt_verify_base_url overrides it; the local settings.php sets it
 * to http://localhost:8080 so a test receipt never points at production.
 */
define('MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL', 'https://sistema.crespcord.com');

/**
 * Builds the absolute public verification URL of a security code (SPEC 147).
 *
 * Lives with the model because both the PDF (the QR content) and the
 * verification page use it.
 *
 * Neither $base_url nor url() is used on purpose: the PDF is rendered by the
 * queue worker, where $base_url can be http://default, and a wrong domain
 * printed on a receipt cannot be corrected afterwards.
 *
 * @param string $security_code
 *   The security code of a receipt version.
 *
 * @return string
 *   {base}/verificar/{security_code}, or '' when the code is empty, so the PDF
 *   draws no QR exactly as it does today for a row without a code.
 */
function myapi_payment_receipt_verify_url($security_code) {
  $security_code = (string) $security_code;
  if ($security_code === '') {
    return '';
  }

  return myapi_payment_receipt_public_base_url() . '/verificar/' . rawurlencode($security_code);
}

/**
 * The public base URL of the site, safe to use from the queue workers.
 *
 * @return string
 *   Without a trailing slash.
 */
function myapi_payment_receipt_public_base_url() {
  $base = rtrim((string) variable_get('myapi_receipt_verify_base_url', MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL), '/');

  // A variable set to an empty value must not print a relative URL.
  return $base === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL : $base;
}

/**
 * The issue date of a receipt version as people read it: "08/12/2026".
 *
 * One definition for the PDF and the public verification page (SPEC 147):
 * the date printed on the paper and the one the page shows are compared by a
 * person, so they are formatted by the same function, in the site timezone.
 *
 * @param int|string|null $created
 *   The 'created' timestamp of the {myapi_payment_receipts} row.
 *
 * @return string
 *   dd/mm/yyyy, or '' when the row has no usable timestamp.
 */
function myapi_payment_receipt_issued_label($created) {
  if (!is_numeric($created) || (int) $created <= 0) {
    return '';
  }

  return format_date((int) $created, 'custom', 'd/m/Y');
}

/**
 * Generates the security code of a receipt version.
 *
 * One byte of drupal_random_bytes() per character, masked with & 31. The mask
 * is uniform because 256 is an exact multiple of 32: every symbol has the same
 * probability, which is what makes the 100 bits real entropy and not a
 * plausible-looking string.
 *
 * The code is stored WITHOUT hyphens. Grouping it for printing is the
 * template's job, and doing it here would store a second, different
 * representation of the same value.
 *
 * A collision with the UNIQUE key on security_code is not handled here: the
 * emission code catches the duplicate and retries, because only it knows how
 * many attempts are acceptable and what to do when they run out.
 *
 * @return string
 *   A 20-character code from MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET.
 */
function myapi_payment_receipt_security_code() {
  $bytes = drupal_random_bytes(MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH);
  $alphabet = MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET;
  $code = '';

  for ($i = 0; $i < MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH; $i++) {
    $code .= $alphabet[ord($bytes[$i]) & 31];
  }

  return $code;
}

/**
 * Loads one row of {myapi_payment_receipts}.
 *
 * The single read of a receipt by id, shared by the PDF renderer and the
 * emission worker (SPEC 140).
 *
 * @param int $receipt_id
 *   The receipt id.
 *
 * @return object|false
 *   The row, or FALSE when it does not exist.
 */
function myapi_payment_receipt_load($receipt_id) {
  return db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.id', (int) $receipt_id)
    ->execute()
    ->fetchObject();
}

/**
 * The current receipt of a payment: the row with the highest version.
 *
 * A payment has one row until its receipt is voided and re-issued (SPEC 145):
 * then each re-issue adds a version, and the app, the download, the voiding
 * and the emission all decide by the highest one.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return object|false
 *   The {myapi_payment_receipts} row, or FALSE when the payment has none.
 */
function myapi_payment_receipt_current($payment_nid) {
  return db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.payment_nid', (int) $payment_nid)
    ->orderBy('r.version', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchObject();
}

/**
 * The current receipt of several payments, in one query.
 *
 * myapi_payment_receipt_current() for a whole page of a listing: the rows of
 * every payment are read once, ordered by version, and the highest of each
 * payment is the one that stays. A payment rarely has more than one version,
 * so the rows read are about as many as the payments asked for.
 *
 * @param array $payment_nids
 *   Payment (pagos) node ids.
 *
 * @return array
 *   payment_nid => {myapi_payment_receipts} row. A payment without a receipt
 *   has no key.
 */
function myapi_payment_receipt_current_multiple(array $payment_nids) {
  $payment_nids = array_values(array_unique(array_map('intval', $payment_nids)));
  if (!$payment_nids) {
    return [];
  }

  $rows = db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.payment_nid', $payment_nids, 'IN')
    ->orderBy('r.version', 'ASC')
    ->execute()
    ->fetchAll();

  // Ascending order: a later version overwrites the earlier one of its
  // payment.
  $current = [];
  foreach ($rows as $row) {
    $current[(int) $row->payment_nid] = $row;
  }

  return $current;
}

/**
 * The local path of a receipt's PDF, when the file is there and readable.
 *
 * The one answer to "can this PDF be attached to a mail?", shared by the mail
 * formatter, which reads the file, and by the back office, which decides
 * whether to offer the resend (SPEC 150).
 *
 * @param int|null $fid
 *   The pdf_fid of the receipt.
 *
 * @return string|null
 *   NULL without a managed file, or when its file is missing or unreadable.
 */
function myapi_payment_receipt_pdf_path($fid) {
  $file = (int) $fid > 0 ? file_load((int) $fid) : FALSE;
  if (!$file || empty($file->uri)) {
    return NULL;
  }

  $path = drupal_realpath($file->uri);
  if (!$path || !is_file($path) || !is_readable($path)) {
    return NULL;
  }

  return $path;
}

/**
 * Whether a file is the PDF of a receipt that is 'generated' right now.
 *
 * Asked by the receipt mail at send time (SPEC 145): the mail leaves the queue
 * one cron after the PDF was stored, and the payment may have been cancelled
 * in between. A voided receipt has no pdf_fid until its watermarked PDF is
 * stored, and afterwards it has the same fid with status 'voided'; neither is
 * a receipt to mail.
 *
 * @param int $fid
 *   The file id the mail was enqueued with.
 *
 * @return bool
 */
function myapi_payment_receipt_is_generated_file($fid) {
  $fid = (int) $fid;
  if ($fid <= 0) {
    return FALSE;
  }

  $id = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['id'])
    ->condition('r.pdf_fid', $fid)
    ->condition('r.status', MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED)
    ->range(0, 1)
    ->execute()
    ->fetchField();

  return $id !== FALSE && $id !== NULL;
}

/**
 * The receipt number as people read it: padded to six digits ("000277").
 *
 * One definition for the PDF, the file name, the mail and the push (SPEC 140).
 * The code under the barcode ({condominium_nid}-{number}) is NOT padded.
 *
 * @param int $number
 *   The receipt number.
 *
 * @return string
 */
function myapi_payment_receipt_number_label($number) {
  return sprintf('%06d', (int) $number);
}

/**
 * Reserves the next receipt number of a condominium.
 *
 * MUST BE CALLED INSIDE AN OPEN TRANSACTION. The row lock this function takes
 * is released at the end of the transaction, not at the end of the function:
 * outside a transaction, the SELECT ... FOR UPDATE would lock nothing by the
 * time the receipt is inserted, and two emissions could take the same number.
 * The LogicException is the guard that turns that silent race into a bug the
 * caller sees immediately.
 *
 * The three statements, in order:
 *
 *  1. INSERT ... ON DUPLICATE KEY UPDATE creates the condominium's counter row
 *     with last_number = field_receipt_start_number - 1, or 0 when the field is
 *     empty. The no-op UPDATE branch is what makes the statement idempotent
 *     without ever resetting a counter that already exists.
 *  2. SELECT ... FOR UPDATE locks that row until the transaction commits or
 *     rolls back.
 *  3. UPDATE last_number = last_number + 1 and the new value is returned.
 *
 * A rollback moves the counter back with the rest of the transaction, so the
 * number is not lost. A failed PDF keeps the row in 'failed' and its number,
 * and a retry reuses it.
 *
 * The number is read from the condominium's field ONLY while creating the
 * counter row: changing field_receipt_start_number afterwards has no effect,
 * which is what the field description warns about.
 *
 * MySQL/MariaDB dependency, stated on purpose: INSERT ... ON DUPLICATE KEY
 * UPDATE and SELECT ... FOR UPDATE are not portable SQL. Production and local
 * both run MariaDB.
 *
 * @param int $condominium_nid
 *   The condominium node id.
 *
 * @return int
 *   The reserved number.
 *
 * @throws LogicException
 *   When there is no open database transaction.
 */
function myapi_payment_receipt_next_number($condominium_nid) {
  if (!Database::getConnection()->inTransaction()) {
    throw new LogicException('myapi_payment_receipt_next_number() must run inside an open transaction.');
  }

  $condominium_nid = (int) $condominium_nid;

  // The start number is read only here, when the counter row is created. An
  // empty or invalid field means "start at 1", which is last_number = 0.
  $node = node_load($condominium_nid);
  $start = 0;
  if ($node && isset($node->field_receipt_start_number[LANGUAGE_NONE][0]['value'])) {
    $start = (int) $node->field_receipt_start_number[LANGUAGE_NONE][0]['value'];
  }
  if ($start < 1) {
    $start = 0;
  }

  db_query(
    'INSERT INTO {myapi_receipt_sequences} (condominium_nid, last_number, changed) VALUES (:condominium_nid, :last_number, :changed) ON DUPLICATE KEY UPDATE condominium_nid = condominium_nid',
    [
      ':condominium_nid' => $condominium_nid,
      ':last_number'     => $start > 0 ? $start - 1 : 0,
      ':changed'         => REQUEST_TIME,
    ]
  );

  $last = db_query(
    'SELECT last_number FROM {myapi_receipt_sequences} WHERE condominium_nid = :condominium_nid FOR UPDATE',
    [':condominium_nid' => $condominium_nid]
  )->fetchField();

  db_query(
    'UPDATE {myapi_receipt_sequences} SET last_number = last_number + 1, changed = :changed WHERE condominium_nid = :condominium_nid',
    [
      ':changed'         => REQUEST_TIME,
      ':condominium_nid' => $condominium_nid,
    ]
  );

  return (int) $last + 1;
}

/**
 * Builds the billing snapshot a receipt freezes for a payer and a unit.
 *
 * Three sources, first match wins:
 *
 *  1. With $payment_nid, the row an operator typed for that payment in the
 *     back office form ({myapi_payment_billing_data}, SPEC 144).
 *     billing_data_id is NULL: that column points at
 *     {myapi_receipt_billing_data}, not at the payment's row.
 *  2. The active row of {myapi_receipt_billing_data} for (uid, unit). Its id
 *     is returned so the receipt can point at it.
 *  3. The user's profile fields and account e-mail, with the address empty and
 *     billing_data_id NULL: no billing row is created on the user's behalf,
 *     because those would be billing data the user never confirmed (SPEC 140,
 *     decision 6).
 *
 * Without $payment_nid the first source is skipped, which is how
 * scripts/local/receipt-pdf-preview.sh calls it.
 *
 * @param int $uid
 *   The payer uid.
 * @param int $unit_nid
 *   The unit (vivienda) node id.
 * @param int|null $payment_nid
 *   The payment (pagos) node id, or NULL.
 *
 * @return array
 *   - billing_data_id: int|NULL, the active row used, or NULL.
 *   - snapshot: the six keys first_name, last_name, document_number, email,
 *     address and phone, always strings.
 */
function myapi_payment_receipt_billing_snapshot($uid, $unit_nid, $payment_nid = NULL) {
  $uid = (int) $uid;
  $unit_nid = (int) $unit_nid;

  if ($payment_nid !== NULL) {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_billing');
    $payment_billing = myapi_payment_billing_load((int) $payment_nid);
    if ($payment_billing !== NULL) {
      return [
        'billing_data_id' => NULL,
        'snapshot'        => $payment_billing,
      ];
    }
  }

  $row = db_select('myapi_receipt_billing_data', 'b')
    ->fields('b', ['id', 'first_name', 'last_name', 'document_number', 'email', 'address', 'phone'])
    ->condition('b.uid', $uid)
    ->condition('b.unit_nid', $unit_nid)
    ->condition('b.status', MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE)
    ->orderBy('b.id', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchObject();

  if ($row) {
    return [
      'billing_data_id' => (int) $row->id,
      'snapshot' => [
        'first_name'      => (string) $row->first_name,
        'last_name'       => (string) $row->last_name,
        'document_number' => (string) $row->document_number,
        'email'           => (string) $row->email,
        'address'         => (string) $row->address,
        'phone'           => (string) $row->phone,
      ],
    ];
  }

  return [
    'billing_data_id' => NULL,
    'snapshot' => myapi_payment_receipt_profile_billing($uid),
  ];
}

/**
 * The billing data a user's profile provides, with no stored row involved.
 *
 * The fallback of myapi_payment_receipt_billing_snapshot() when the user has
 * no 'active' row, and the 'defaults' that GET /api/v1/units/%/billing-data
 * answers to prefill the app's form (SPEC 142). One function so the receipt
 * and the form can never disagree on what "the profile's data" means.
 *
 * @param int $uid
 *   The user id.
 *
 * @return array
 *   The six keys first_name, last_name, document_number, email, address and
 *   phone, always strings. 'dni' maps to document_number, the email is the
 *   account's, and address is always '' because the profile has none.
 */
function myapi_payment_receipt_profile_billing($uid) {
  $uid = (int) $uid;
  $profile = myapi_user_fetch_profile_fields($uid);
  $account = user_load($uid);

  return [
    'first_name'      => (string) ($profile['first_name'] ?? ''),
    'last_name'       => (string) ($profile['last_name'] ?? ''),
    'document_number' => (string) ($profile['dni'] ?? ''),
    'email'           => $account && !empty($account->mail) ? (string) $account->mail : '',
    'address'         => '',
    'phone'           => (string) ($profile['phone'] ?? ''),
  ];
}

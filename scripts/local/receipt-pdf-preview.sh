#!/bin/bash
#
# SPEC 139 — Local-only payment receipt PDF preview.
#
#   scripts/local/receipt-pdf-preview.sh <payment_nid>
#
# Given the nid of a 'pagos' node in the LOCAL database, it creates a 'pending'
# receipt version (with a real number + security code) inside a transaction,
# renders the PDF, and writes it to:
#   .local/receipt-preview/receipt-{id}.pdf
#
# It refuses to run unless the Drupal database hostname is the local
# docker-compose 'db' container. Nothing here ever touches production.

set -euo pipefail

. "$(dirname "$0")/lib.sh"

# --- Arguments -----------------------------------------------------------
if [ "$#" -lt 1 ]; then
  echo "Uso: $0 <payment_nid>" >&2
  exit 1
fi
PAYMENT_NID="$1"
if ! [[ "$PAYMENT_NID" =~ ^[0-9]+$ ]]; then
  echo "payment_nid debe ser un entero: '$PAYMENT_NID'" >&2
  exit 1
fi

# --- Local-only guard ----------------------------------------------------
require_services web
require_services db

# The only acceptable database host is the local docker-compose 'db' container.
DB_HOSTNAME="$(
  drush_local status 2>/dev/null \
    | awk -F':[[:space:]]*' '/Database hostname/ { gsub(/[[:space:]]/, "", $2); print $2; exit }'
)"
LOCAL_DB_HOST="db"
if [ "$DB_HOSTNAME" != "$LOCAL_DB_HOST" ]; then
  echo "⛔ Se niega a ejecutar: el host de la base de datos es '${DB_HOSTNAME:-desconocido}', no el contenedor local '$LOCAL_DB_HOST'." >&2
  echo "   Este script solo funciona contra la BD local; producción no se toca." >&2
  exit 1
fi

# --- Output directory ----------------------------------------------------
OUT_DIR_HOST="$REPO/.local/receipt-preview"
mkdir -p "$OUT_DIR_HOST"

# --- drush php-eval as www-data -----------------------------------------
read -r -d '' PHP_TEMPLATE <<'PHP_EOF' || true
$payment_nid = (int) __PAYMENT_NID__;

// php-eval does not guarantee myapi's files[] are loaded; pull them in.
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');
module_load_include('inc', 'myapi', 'includes/myapi.user');

$payment = node_load($payment_nid);
if (!$payment || (isset($payment->type) && $payment->type !== 'pagos')) {
  fwrite(STDERR, "No existe el nodo pagos $payment_nid.\n");
  exit(1);
}

// Condominium via field_vivienda -> field_condominio.
$unit_nid = 0;
if (isset($payment->field_vivienda[LANGUAGE_NONE][0]['target_id'])) {
  $unit_nid = (int) $payment->field_vivienda[LANGUAGE_NONE][0]['target_id'];
}
$condominium_nid = 0;
if ($unit_nid > 0) {
  $vivienda = node_load($unit_nid);
  if ($vivienda && isset($vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
    $condominium_nid = (int) $vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'];
  }
}
if ($condominium_nid <= 0) {
  fwrite(STDERR, "No se pudo determinar el condominio del pago $payment_nid.\n");
  exit(1);
}
$condominium = node_load($condominium_nid);
if (!$condominium || (isset($condominium->type) && $condominium->type !== 'condominio')) {
  fwrite(STDERR, "No existe el condominio $condominium_nid.\n");
  exit(1);
}

// --- billing data -------------------------------------------------------
// Create myapi_receipt_billing_data from the payment owner's profile if the
// payment does not already have one (no active row for this user + unit).
$uid = (int) $payment->uid;

$billing_data_id = NULL;
$existing = db_select('myapi_receipt_billing_data', 'b')
  ->fields('b', array('id'))
  ->condition('uid', $uid)
  ->condition('unit_nid', $unit_nid)
  ->condition('status', 'active')
  ->range(0, 1)
  ->execute()
  ->fetchObject();

if ($existing) {
  $billing_data_id = (int) $existing->id;
}
else {
  $profile = function_exists('myapi_user_fetch_profile_fields') ? myapi_user_fetch_profile_fields($uid) : array();
  $account = user_load($uid);
  $email = ($account && !empty($account->mail)) ? $account->mail : '';
  $first_name = !empty($profile['first_name']) ? $profile['first_name'] : '';
  $last_name  = !empty($profile['last_name'])  ? $profile['last_name']  : '';
  $document   = !empty($profile['dni'])        ? $profile['dni']        : '';
  $phone     = !empty($profile['phone'])       ? $profile['phone']      : '';

  $billing_data_id = db_insert('myapi_receipt_billing_data')
    ->fields(array(
      'uid'             => $uid,
      'unit_nid'        => $unit_nid,
      'first_name'      => (string) $first_name,
      'last_name'       => (string) $last_name,
      'document_number' => (string) $document,
      'email'           => (string) $email,
      'address'         => '',
      'phone'           => (string) $phone,
      'status'          => 'active',
      'created'         => REQUEST_TIME,
      'changed'         => REQUEST_TIME,
    ))
    ->execute();
}

// billing_snapshot: exactly the six keys (SPEC 138), copied from billing data.
$billing = db_select('myapi_receipt_billing_data', 'b')
  ->fields('b', array('first_name','last_name','document_number','email','address','phone'))
  ->condition('id', (int) $billing_data_id)
  ->execute()
  ->fetchObject();
if (!$billing) {
  fwrite(STDERR, "No se pudieron obtener los datos de facturacion.\n");
  exit(1);
}
$billing_snapshot = json_encode(array(
  'first_name'      => (string) $billing->first_name,
  'last_name'       => (string) $billing->last_name,
  'document_number' => (string) $billing->document_number,
  'email'           => (string) $billing->email,
  'address'         => (string) $billing->address,
  'phone'           => (string) $billing->phone,
));

// --- insert pending receipt inside a transaction ------------------------
$tx = db_transaction();
$receipt_id = 0;
try {
  $number = myapi_payment_receipt_next_number($condominium_nid);
  $security_code = myapi_payment_receipt_security_code();
  $receipt_id = db_insert('myapi_payment_receipts')
    ->fields(array(
      'condominium_nid'  => $condominium_nid,
      'number'           => (int) $number,
      'version'          => 1,
      'payment_nid'      => $payment_nid,
      'billing_data_id'  => (int) $billing_data_id,
      'billing_snapshot' => $billing_snapshot,
      'security_code'    => $security_code,
      'pdf_fid'          => NULL,
      'status'           => 'pending',
      'created'          => REQUEST_TIME,
    ))
    ->execute();
}
catch (Exception $e) {
  $tx->rollback();
  throw $e;
}
unset($tx); // commit before rendering (PDF is generated after commit)

// --- render + write PDF -------------------------------------------------
$pdf = myapi_payment_receipt_pdf_render((int) $receipt_id);

// Write to a world-writable temp inside the container; the shell copies it
// out to the host .local/receipt-preview (container .local is root-owned).
$tmp_path = sys_get_temp_dir() . '/myapi-receipt-' . (int) $receipt_id . '.pdf';
if (file_put_contents($tmp_path, $pdf) === false) {
  fwrite(STDERR, "No se pudo escribir $tmp_path\n");
  exit(1);
}
echo 'RECEIPT_ID=' . (int) $receipt_id . ';TMP=' . $tmp_path . "\n";
PHP_EOF

PHP_CODE="${PHP_TEMPLATE//__PAYMENT_NID__/$PAYMENT_NID}"

# Run as www-data inside the web container.
RESULT="$(drush_local php-eval "$PHP_CODE")"

RECEIPT_ID="$(printf '%s' "$RESULT" | sed -n 's/.*RECEIPT_ID=\([0-9][0-9]*\);.*/\1/p' | tail -1)"
TMP_PATH="$(printf '%s' "$RESULT" | sed -n 's/.*TMP=\(.*\)/\1/p' | tail -1)"

if [ -z "$RECEIPT_ID" ] || [ -z "$TMP_PATH" ]; then
  echo "No se obtuvo resultado de drush php-eval:" >&2
  printf '%s\n' "$RESULT" >&2
  exit 1
fi

# Copy the rendered PDF out of the container to host .local/receipt-preview.
OUT_FILE="$OUT_DIR_HOST/receipt-$RECEIPT_ID.pdf"
dc cp "web:$TMP_PATH" "$OUT_FILE"
web_exec rm -f "$TMP_PATH" || true

echo "$OUT_FILE"

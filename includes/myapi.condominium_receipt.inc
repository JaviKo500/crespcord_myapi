<?php

/**
 * @file
 * What a condominium is missing for its payment receipts (SPEC 151).
 *
 * The receipt PDF prints four things of the issuing condominium: RUC, address,
 * phone and logo (SPEC 139). All four are optional, so a receipt can go out
 * with a hole nobody noticed. This file answers which of them a condominium
 * lacks and what its last receipt number was, and builds the texts the back
 * office shows about it in three places: the condominium form, the payment
 * form and the receipts list.
 *
 * Nothing here blocks anything: the notices inform, the receipt is still
 * issued (SPEC 140).
 *
 * The labels and messages are back office strings, in Spanish, and do not go
 * through myapi_t(), which is the API's catalogue.
 */

/**
 * The four receipt data of a condominium, as key => back office label.
 *
 * The order is the one every notice lists them in.
 *
 * @return array
 */
function myapi_condominium_receipt_labels() {
  return [
    'ruc'     => 'RUC / Cédula',
    'address' => 'Dirección',
    'phone'   => 'Teléfono',
    'logo'    => 'Logo',
  ];
}

/**
 * Which receipt data a condominium lacks.
 *
 * A text field is missing when it is empty or only whitespace. The logo is
 * asked to the PDF itself: when myapi_payment_receipt_pdf_logo_path() answers
 * NULL (no file, not a PNG or JPEG, or a damaged image) the PDF will not draw
 * it, so it counts as missing here. That way a notice never contradicts what
 * the receipt prints.
 *
 * @param object $condominium
 *   A loaded 'condominio' node.
 *
 * @return array
 *   Keys of myapi_condominium_receipt_labels(), in that order. Empty when the
 *   condominium has the four.
 */
function myapi_condominium_receipt_missing($condominium) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $text_fields = [
    'ruc'     => 'field_ruc',
    'address' => 'field_direccion',
    'phone'   => 'field_telefono',
  ];

  $missing = [];
  foreach ($text_fields as $key => $field) {
    $value = myapi_payment_receipt_pdf_text(myapi_payment_receipt_pdf_field($condominium, $field, 'value'));
    if (myapi_payment_receipt_pdf_blank($value)) {
      $missing[] = $key;
    }
  }

  if (myapi_payment_receipt_pdf_logo_path($condominium) === NULL) {
    $missing[] = 'logo';
  }

  return $missing;
}

/**
 * The missing data as the list a notice prints: "RUC / Cédula, Logo".
 *
 * @param array $missing
 *   What myapi_condominium_receipt_missing() returned.
 *
 * @return string
 *   Plain text. '' when nothing is missing.
 */
function myapi_condominium_receipt_missing_text(array $missing) {
  $labels = myapi_condominium_receipt_labels();

  $names = [];
  foreach ($missing as $key) {
    if (isset($labels[$key])) {
      $names[] = $labels[$key];
    }
  }

  return implode(', ', $names);
}

/**
 * The last receipt number a condominium handed out, as the PDF prints it.
 *
 * Read from {myapi_receipt_sequences} (SPEC 138). The counter row is created
 * by the first receipt of the condominium, so no row means no receipt yet.
 *
 * @param int $condominium_nid
 *   The condominium node id.
 *
 * @return string|null
 *   Six digits ("000026"), or NULL when the condominium has no counter.
 */
function myapi_condominium_receipt_last_number($condominium_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $last = db_select('myapi_receipt_sequences', 's')
    ->fields('s', ['last_number'])
    ->condition('s.condominium_nid', (int) $condominium_nid)
    ->execute()
    ->fetchField();

  if ($last === FALSE || $last === NULL) {
    return NULL;
  }

  return myapi_payment_receipt_number_label($last);
}

/**
 * The line about the counter in the condominium form.
 *
 * @param string|null $last_number
 *   What myapi_condominium_receipt_last_number() returned.
 *
 * @return string
 *   Plain text.
 */
function myapi_condominium_receipt_last_number_text($last_number) {
  if ($last_number === NULL) {
    return 'Este condominio todavía no ha emitido comprobantes. El primero llevará el número inicial indicado abajo.';
  }

  return 'Último comprobante emitido: ' . $last_number;
}

/**
 * The notice of the condominium form.
 *
 * @param array $missing
 *   What myapi_condominium_receipt_missing() returned.
 *
 * @return string
 *   Plain text. '' when nothing is missing.
 */
function myapi_condominium_receipt_form_notice(array $missing) {
  $list = myapi_condominium_receipt_missing_text($missing);
  if ($list === '') {
    return '';
  }

  return 'Los comprobantes de este condominio saldrán sin: ' . $list . '. Complete esos datos en este formulario.';
}

/**
 * The notice of the payment form.
 *
 * @param object $condominium
 *   The condominium of the payment's unit.
 * @param array $missing
 *   What myapi_condominium_receipt_missing() returned for it.
 *
 * @return string
 *   HTML, already escaped. '' when nothing is missing.
 */
function myapi_condominium_receipt_payment_notice($condominium, array $missing) {
  $list = myapi_condominium_receipt_missing_text($missing);
  if ($list === '') {
    return '';
  }

  return 'El comprobante de este pago saldrá sin: ' . check_plain($list)
    . '. Son datos del condominio ' . myapi_condominium_receipt_name($condominium) . '.';
}

/**
 * One line of the receipts list notice: the condominium and what it lacks.
 *
 * @param object $condominium
 *   An incomplete condominium.
 * @param array $missing
 *   What myapi_condominium_receipt_missing() returned for it.
 *
 * @return string
 *   HTML, already escaped. '' when nothing is missing.
 */
function myapi_condominium_receipt_list_line($condominium, array $missing) {
  $list = myapi_condominium_receipt_missing_text($missing);
  if ($list === '') {
    return '';
  }

  return myapi_condominium_receipt_name($condominium) . ': ' . check_plain($list);
}

/**
 * The condominium's name, linked to its edit form when the operator may edit.
 *
 * node_access('update') decides: a link the operator cannot follow would end
 * in a 403, so without that permission the name goes as plain text.
 *
 * @param object $condominium
 *   A loaded 'condominio' node.
 *
 * @return string
 *   HTML, the name escaped either way.
 */
function myapi_condominium_receipt_name($condominium) {
  $title = isset($condominium->title) ? (string) $condominium->title : '';

  if (!empty($condominium->nid) && node_access('update', $condominium)) {
    return l($title, 'node/' . (int) $condominium->nid . '/edit');
  }

  return check_plain($title);
}

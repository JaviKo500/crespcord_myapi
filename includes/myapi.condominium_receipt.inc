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

/**
 * Adds the "Comprobantes de pago" block to the 'condominio' node form.
 *
 * Only when editing an existing condominium; a new one has neither a counter
 * nor saved data to judge. The block carries the last receipt number (or that
 * there is none yet) and, when the condominium lacks receipt data, the notice
 * listing it. What is judged is the saved node, the one a receipt issued right
 * now would print.
 *
 * Once the condominium has a counter, "Número inicial de comprobantes" is
 * disabled with a note: the field is read only when the counter row is created
 * (SPEC 138), so editing it afterwards has no effect. A disabled element keeps
 * its stored value on save.
 *
 * Everything is markup inside the form, not drupal_set_message(), and nothing
 * here stops the form from being saved. A failure while working any of it out
 * is logged and the form is shown without the block.
 *
 * @param array $form
 *   The node form.
 */
function myapi_condominium_receipt_form_alter(array &$form) {
  $node = $form['#node'] ?? NULL;
  if (!$node || empty($node->nid)) {
    return;
  }

  try {
    $last_number = myapi_condominium_receipt_last_number($node->nid);
    $notice = myapi_condominium_receipt_form_notice(myapi_condominium_receipt_missing($node));
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Condominium receipt block failed for node @nid: @message', [
      '@nid'     => (int) $node->nid,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return;
  }

  $form['myapi_condominium_receipt'] = [
    '#type'        => 'fieldset',
    '#title'       => 'Comprobantes de pago',
    '#collapsible' => FALSE,
  ];
  // The block reads "el número inicial indicado abajo": keep it right above
  // that field wherever the bundle's field order puts it.
  if (isset($form['field_receipt_start_number']['#weight'])) {
    $form['myapi_condominium_receipt']['#weight'] = $form['field_receipt_start_number']['#weight'] - 0.5;
  }

  $form['myapi_condominium_receipt']['last_number'] = [
    '#markup' => '<p class="myapi-condominium-receipt-last-number">'
      . check_plain(myapi_condominium_receipt_last_number_text($last_number)) . '</p>',
  ];

  if ($notice !== '') {
    $form['myapi_condominium_receipt']['missing'] = [
      '#markup' => '<p class="myapi-condominium-receipt-missing"><strong>'
        . check_plain($notice) . '</strong></p>',
    ];
  }

  if ($last_number !== NULL && isset($form['field_receipt_start_number'])) {
    $note = 'Ya no se puede cambiar: el condominio ya emitió comprobantes.';
    $form['field_receipt_start_number']['#disabled'] = TRUE;

    // The description a number widget shows lives on its 'value' element.
    $language = $form['field_receipt_start_number']['#language'] ?? LANGUAGE_NONE;
    if (isset($form['field_receipt_start_number'][$language][0]['value'])) {
      $form['field_receipt_start_number'][$language][0]['value']['#description'] = $note;
    }
    else {
      $form['field_receipt_start_number']['#description'] = $note;
    }
  }
}

/**
 * The notice the payment form shows about the condominium of a payment.
 *
 * For a stored payment that has no receipt yet (the caller knows that): when
 * the payment has a unit and the unit's condominium lacks receipt data, the
 * notice says what the receipt will go out without. The unit and its
 * condominium are resolved with the functions the emission uses (SPEC 140).
 *
 * Never throws: a failure is logged and answered as "no notice", so it never
 * stops the payment form from opening.
 *
 * @param object $payment
 *   The stored 'pagos' node.
 *
 * @return string
 *   HTML, already escaped. '' when there is nothing to say.
 */
function myapi_condominium_receipt_payment_form_notice($payment) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

    $unit_nid = myapi_payment_receipt_issue_unit_nid($payment);
    if ($unit_nid === NULL) {
      return '';
    }

    $condominium_nid = myapi_payment_receipt_issue_condominium_nid($unit_nid);
    $condominium = $condominium_nid ? node_load($condominium_nid) : FALSE;
    if (!$condominium) {
      return '';
    }

    return myapi_condominium_receipt_payment_notice($condominium, myapi_condominium_receipt_missing($condominium));
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Condominium receipt notice failed for payment @nid: @message', [
      '@nid'     => isset($payment->nid) ? (int) $payment->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return '';
  }
}

/**
 * The condominiums that lack receipt data, among the given ones.
 *
 * Evaluating the logo is not free: myapi_payment_receipt_pdf_logo_path()
 * decodes the image with GD, once per condominium that has one, and this runs
 * for every condominium given (about a hundred on this site). Nothing is
 * cached: a cached answer could contradict what the PDF draws when a logo
 * file changes without its node being saved.
 *
 * @param array $condominium_nids
 *   Condominium node ids, in the order the result must keep.
 *
 * @return array
 *   One entry per incomplete condominium: 'node' (the loaded node) and
 *   'missing' (what myapi_condominium_receipt_missing() returned). A nid that
 *   does not load is skipped.
 */
function myapi_condominium_receipt_incomplete(array $condominium_nids) {
  $condominium_nids = array_values(array_map('intval', $condominium_nids));
  if (!$condominium_nids) {
    return [];
  }

  $nodes = node_load_multiple($condominium_nids);

  $incomplete = [];
  foreach ($condominium_nids as $nid) {
    if (!isset($nodes[$nid])) {
      continue;
    }
    $missing = myapi_condominium_receipt_missing($nodes[$nid]);
    if ($missing) {
      $incomplete[] = ['node' => $nodes[$nid], 'missing' => $missing];
    }
  }

  return $incomplete;
}

/**
 * The collapsed block of the receipts list: condominiums with incomplete data.
 *
 * A collapsed fieldset titled "Condominios con datos incompletos (N)" with one
 * line per condominium: its name, linked to its edit form when the operator
 * may edit it, and what it lacks. Markup inside the page, not
 * drupal_set_message().
 *
 * Never throws: a failure is logged and answered as "no block", so it never
 * stops the list from opening.
 *
 * @param array $condominium_nids
 *   The condominiums the list offers, in display order.
 *
 * @return array
 *   A render array. Empty when no condominium is incomplete.
 */
function myapi_condominium_receipt_list_block(array $condominium_nids) {
  try {
    $items = [];
    foreach (myapi_condominium_receipt_incomplete($condominium_nids) as $entry) {
      $items[] = myapi_condominium_receipt_list_line($entry['node'], $entry['missing']);
    }
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Condominium receipt list block failed: @message', [
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return [];
  }

  if (!$items) {
    return [];
  }

  // A fieldset outside a form is not processed by the Form API, so the
  // collapse behaviour is asked for by hand: the two classes and the library.
  return [
    '#type'        => 'fieldset',
    '#title'       => 'Condominios con datos incompletos (' . count($items) . ')',
    '#collapsible' => TRUE,
    '#collapsed'   => TRUE,
    '#attributes'  => ['class' => ['collapsible', 'collapsed', 'myapi-condominium-receipt-incomplete']],
    '#attached'    => ['library' => [['system', 'drupal.collapse']]],
    'list'         => [
      '#theme' => 'item_list',
      '#items' => $items,
    ],
  ];
}

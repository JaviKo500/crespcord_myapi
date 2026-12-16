<?php

/**
 * @file
 * Billing data typed by an operator for one payment (SPEC 144).
 *
 * The back office payment form carries a "Datos de facturación" block. What the
 * operator types there is stored in {myapi_payment_billing_data}, one row per
 * payment, and wins over the payer's own billing data when the receipt is
 * issued. The row belongs to the payment, not to a user or a unit, so it works
 * for residents who do not use the app.
 */

/**
 * The six billing keys, in the order of the form and the receipt snapshot.
 */
const MYAPI_PAYMENT_BILLING_KEYS = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

/**
 * Builds the "Datos de facturación" block of the 'pagos' node form.
 *
 * A #tree fieldset under 'myapi_billing' with six text fields, not Field API
 * fields. Three states:
 *
 * - new payment: empty and editable;
 * - existing payment without a receipt: its row's values, or empty; editable.
 *   Without a row (SPEC 148): the billing data the payer registered in the
 *   app for the unit is loaded into the six inputs, with a note; when the
 *   payer has none, a read-only preview of the profile data the receipt would
 *   carry is shown under the empty inputs;
 *   When the condominium of the payment's unit lacks receipt data, a notice
 *   says what the receipt will go out without (SPEC 151);
 * - existing payment with a receipt, in any status: the snapshot of the
 *   current receipt, disabled, with a note. An issued receipt does not change
 *   (SPEC 142). An operator who may open the back office receipts list also
 *   gets a "Ver comprobante" link to that receipt's detail (SPEC 146).
 *
 * The labels and messages are back office strings, in Spanish, and do not go
 * through myapi_t(), which is the API's catalogue.
 *
 * @param array $form
 *   The node form.
 * @param array $form_state
 *   The form state.
 */
function myapi_payment_billing_form_alter(array &$form, array &$form_state) {
  $node = $form['#node'] ?? NULL;
  $payment_nid = ($node && !empty($node->nid)) ? (int) $node->nid : 0;

  $values = NULL;
  $receipt = FALSE;
  if ($payment_nid) {
    // The current receipt is the row with the highest version (SPEC 145).
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
    $receipt = myapi_payment_receipt_current($payment_nid);
    $values = $receipt
      ? myapi_payment_billing_decode_snapshot($receipt->billing_snapshot)
      : myapi_payment_billing_load($payment_nid);
  }
  $locked = (bool) $receipt;

  // SPEC 148: a payment with no receipt and no operator row gets its receipt
  // data from the payer. The app's billing data is loaded into the inputs;
  // the profile fallback is only previewed, because it is not billing data
  // anyone confirmed and has no address.
  $preview = NULL;
  $prefilled = NULL;
  if (!$locked && $payment_nid && $values === NULL) {
    $preview = myapi_payment_billing_preview($node);
    if ($preview !== NULL && $preview['source'] === 'unit') {
      $prefilled = $preview['values'];
      $values = $prefilled;
    }
  }

  $form['myapi_billing'] = [
    '#type'        => 'fieldset',
    '#title'       => 'Datos de facturación',
    '#tree'        => TRUE,
    '#weight'      => 50,
    '#collapsible' => FALSE,
    '#description' => $locked
      ? 'Este pago ya tiene comprobante: se muestran los datos con los que se emitió y no se pueden cambiar.'
      : 'Opcional. Si rellena un campo, los seis son obligatorios. Estos datos se imprimen en el comprobante de este pago y el PDF se envía al correo indicado.',
  ];

  foreach (myapi_payment_billing_fields() as $key => $field) {
    $form['myapi_billing'][$key] = [
      '#type'          => 'textfield',
      '#title'         => $field['label'],
      '#maxlength'     => $field['maxlength'],
      '#default_value' => $values[$key] ?? '',
      '#disabled'      => $locked,
    ];
  }

  if ($prefilled !== NULL) {
    // What the inputs were loaded with, kept server side. A save that sends
    // them back unchanged stores no row (myapi_payment_billing_is_untouched()),
    // so the receipt still follows what the resident has in the app when the
    // payment is completed.
    $form['myapi_billing']['prefilled'] = [
      '#type'  => 'value',
      '#value' => $prefilled,
    ];
    $form['myapi_billing']['prefilled_note'] = [
      '#markup' => '<p class="myapi-billing-prefilled">Son los datos de facturación que el usuario registró en la app para esta vivienda. Si los cambia aquí, el comprobante de este pago usará los que usted escriba.</p>',
    ];
  }
  elseif ($preview !== NULL) {
    $form['myapi_billing']['preview'] = [
      '#type'   => 'item',
      '#title'  => 'Datos con los que se emitirá el comprobante',
      '#markup' => myapi_payment_billing_preview_markup($preview),
    ];
  }

  if ($locked) {
    // The way from the payment to its receipt (SPEC 146, decision 17). Same
    // access as the page it leads to, so the link never ends in a 403.
    if (myapi_payments_admin_access()) {
      module_load_include('inc', 'myapi', 'includes/myapi.payment_receipts_admin');
      $form['myapi_billing']['receipt_link'] = [
        '#markup' => '<p>' . l('Ver comprobante', myapi_payment_receipts_admin_detail_path($receipt->id)) . '</p>',
      ];
    }

    return;
  }

  // SPEC 151: while the receipt is not issued there is still time to complete
  // the condominium's data. Text inside the block, never a blocker.
  if ($payment_nid) {
    module_load_include('inc', 'myapi', 'includes/myapi.condominium_receipt');
    $condominium_notice = myapi_condominium_receipt_payment_form_notice($node);
    if ($condominium_notice !== '') {
      $form['myapi_billing']['condominium_notice'] = [
        '#markup' => '<p class="myapi-billing-condominium-notice"><strong>' . $condominium_notice . '</strong></p>',
      ];
    }
  }

  // The prefill button. A Form API #ajax callback, served by system/ajax with
  // the form's own token. It validates nothing but the unit and submits
  // nothing: it only copies values into the six inputs, and the operator
  // reviews them and saves the payment.
  $form['myapi_billing']['prefill'] = [
    '#type'                    => 'submit',
    '#value'                   => 'Usar los datos del último comprobante de esta vivienda',
    '#name'                    => 'myapi_billing_prefill',
    '#parents'                 => ['myapi_billing_prefill'],
    '#limit_validation_errors' => [['field_vivienda']],
    '#submit'                  => [],
    '#ajax'                    => [
      'callback' => 'myapi_payment_billing_prefill_ajax',
      'progress' => ['type' => 'throbber', 'message' => NULL],
    ],
  ];
  $form['myapi_billing']['prefill_message'] = [
    '#markup' => '<div id="myapi-billing-prefill-message"></div>',
  ];

  // Setting #process replaces the fieldset's defaults, so they are kept and
  // the guard runs after them, before the button's own input is read.
  $form['myapi_billing']['#process'] = array_merge(
    (array) element_info_property('fieldset', '#process', []),
    ['myapi_payment_billing_process_block']
  );

  // The callback lives in this include, and system/ajax retrieves the form
  // from the cache without running this alter again.
  form_load_include($form_state, 'inc', 'myapi', 'includes/myapi.payment_billing');
}

/**
 * The billing data the receipt of a payment would carry if issued now.
 *
 * For a payment without a receipt and without an operator row (SPEC 148). It
 * resolves the unit, the payer and the snapshot with the functions the
 * emission uses (SPEC 140), so the preview and the receipt cannot disagree.
 * It reads only: nothing is stored.
 *
 * Never throws: a failure is logged and answered as "no preview", so it never
 * stops the payment form from opening.
 *
 * @param object $node
 *   The stored 'pagos' node.
 *
 * @return array|null
 *   - source: 'unit' when the values are the payer's active billing data for
 *     the unit (SPEC 142), 'profile' when they come from the payer's profile.
 *   - values: the six keys as strings.
 *   NULL when the payment has no unit, or the six values are empty.
 */
function myapi_payment_billing_preview($node) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $unit_nid = myapi_payment_receipt_issue_unit_nid($node);
    if ($unit_nid === NULL) {
      return NULL;
    }

    $payer_uid = myapi_payment_receipt_issue_payer_uid($node, $unit_nid);
    $billing = myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid);

    $values = [];
    foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
      $values[$key] = (string) ($billing['snapshot'][$key] ?? '');
    }
    if (!array_filter($values, 'strlen')) {
      return NULL;
    }

    return [
      'source' => $billing['billing_data_id'] !== NULL ? 'unit' : 'profile',
      'values' => $values,
    ];
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment billing preview failed for payment @nid: @message', [
      '@nid'     => isset($node->nid) ? (int) $node->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return NULL;
  }
}

/**
 * Whether a submitted block is the app's billing data, sent back unchanged.
 *
 * The form loads the payer's billing data into the inputs and keeps a copy in
 * the 'prefilled' value element (SPEC 148). When the six submitted values
 * still equal that copy the operator typed nothing: the block is neither
 * validated nor stored.
 *
 * @param array $submitted
 *   The 'myapi_billing' values.
 *
 * @return bool
 */
function myapi_payment_billing_is_untouched(array $submitted) {
  if (!isset($submitted['prefilled']) || !is_array($submitted['prefilled'])) {
    return FALSE;
  }

  return myapi_payment_billing_trim($submitted) === myapi_payment_billing_trim($submitted['prefilled']);
}

/**
 * The HTML of the billing preview: where the data comes from, and the six
 * values.
 *
 * Back office strings, in Spanish, like the rest of the block. Every value is
 * escaped; an empty one shows as a dash.
 *
 * @param array $preview
 *   What myapi_payment_billing_preview() returns.
 *
 * @return string
 */
function myapi_payment_billing_preview_markup(array $preview) {
  $origin = $preview['source'] === 'unit'
    ? 'Son los datos de facturación que el usuario registró en la app para esta vivienda.'
    : 'No hay datos de facturación registrados en la app para esta vivienda: se usarán los del perfil del usuario, sin dirección.';

  $items = '';
  foreach (myapi_payment_billing_fields() as $key => $field) {
    $value = $preview['values'][$key] ?? '';
    $items .= '<li><strong>' . check_plain($field['label']) . ':</strong> '
      . ($value === '' ? '—' : check_plain($value)) . '</li>';
  }

  return '<div class="myapi-billing-preview">'
    . '<p>' . $origin . ' Si rellena los campos de arriba, se usarán esos en su lugar.</p>'
    . '<ul>' . $items . '</ul>'
    . '</div>';
}

/**
 * #process of the billing block: only an AJAX request may press the prefill.
 *
 * The hide_submit module binds a click handler to every submit button that
 * appends a hidden input with the button's name and value. A slow click on the
 * prefill button (the AJAX answer arrives and re-enables it before the mouse
 * is released) leaves `myapi_billing_prefill` in the form, and the next
 * "Guardar" posts it next to `op`. Drupal then takes the prefill button as
 * the triggering element: no submit handler runs, and the operator is
 * redirected to an empty form with nothing saved.
 *
 * Runs before the button's input is read (children are built after their
 * parent's #process), and drops the button's value from any request that was
 * not triggered by that button through Drupal's AJAX (`_triggering_element_name`).
 *
 * @param array $element
 *   The billing fieldset.
 * @param array $form_state
 *   The form state.
 *
 * @return array
 *   The element, unchanged.
 */
function myapi_payment_billing_process_block(array $element, array &$form_state) {
  $triggered_by = $form_state['input']['_triggering_element_name'] ?? NULL;
  if ($triggered_by !== 'myapi_billing_prefill') {
    unset($form_state['input']['myapi_billing_prefill']);
  }
  return $element;
}

/**
 * The #ajax callback of the prefill button.
 *
 * Reads the unit picked in field_vivienda and fills the six inputs with the
 * snapshot of that unit's latest receipt. Without a unit, or without a
 * receipt the current user may see, the block is left as it is and a message
 * says why. Nothing is saved.
 *
 * @param array $form
 *   The node form.
 * @param array $form_state
 *   The form state, whose values hold only field_vivienda.
 *
 * @return array
 *   An 'ajax' render array of commands.
 */
function myapi_payment_billing_prefill_ajax($form, $form_state) {
  global $user;

  $unit_nid = myapi_payment_billing_prefill_unit($form_state);
  $snapshot = $unit_nid ? myapi_payment_billing_last_snapshot($unit_nid, $user) : NULL;

  return [
    '#type'     => 'ajax',
    '#commands' => myapi_payment_billing_prefill_commands($unit_nid, $snapshot),
  ];
}

/**
 * The unit picked in the form, from the values the prefill button validated.
 *
 * @param array $form_state
 *   The form state.
 *
 * @return int
 *   The unit nid, or 0 when none is picked.
 */
function myapi_payment_billing_prefill_unit(array $form_state) {
  $field = $form_state['values']['field_vivienda'] ?? NULL;
  if (!is_array($field)) {
    return 0;
  }
  foreach ($field as $items) {
    if (is_array($items) && isset($items[0]['target_id']) && is_numeric($items[0]['target_id'])) {
      return (int) $items[0]['target_id'];
    }
  }
  return 0;
}

/**
 * The commands that fill the block, or explain why it was not filled.
 *
 * @param int $unit_nid
 *   The picked unit, or 0.
 * @param array|null $snapshot
 *   The six values to copy, or NULL.
 *
 * @return array
 *   Ajax commands.
 */
function myapi_payment_billing_prefill_commands($unit_nid, $snapshot) {
  $message_selector = '#myapi-billing-prefill-message';

  if (!$unit_nid) {
    return [ajax_command_html($message_selector, '<div class="messages warning">Elija primero la vivienda del pago.</div>')];
  }
  if ($snapshot === NULL) {
    return [ajax_command_html($message_selector, '<div class="messages warning">Esta vivienda no tiene comprobantes anteriores.</div>')];
  }

  $commands = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $commands[] = ajax_command_invoke('input[name="myapi_billing[' . $key . ']"]', 'val', [$snapshot[$key]]);
  }
  $commands[] = ajax_command_html($message_selector, '<div class="messages status">Datos copiados del último comprobante de la vivienda. Revíselos antes de guardar.</div>');
  return $commands;
}

/**
 * The billing values of a unit's latest receipt, for the prefill.
 *
 * The receipt with the highest 'created' (then id) among the unit's payments,
 * in any status but 'voided'. A building admin only gets data of units of
 * their condominiums (SPEC 49); for any other unit the answer is the same as
 * "no receipts".
 *
 * Two queries instead of a join: the payments of the unit, then their latest
 * receipt.
 *
 * @param int $unit_nid
 *   The unit (vivienda) node id.
 * @param object $account
 *   The user asking.
 *
 * @return array|null
 *   The six keys as strings, or NULL.
 */
function myapi_payment_billing_last_snapshot($unit_nid, $account) {
  $unit_nid = (int) $unit_nid;
  if ($unit_nid <= 0) {
    return NULL;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.building_admin');
  if (myapi_building_admin_is($account)) {
    module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
    $allowed = array_map('intval', myapi_building_admin_condominium_ids($account));
    $unit_condominiums = array_map('intval', myapi_units_condominium_nids([$unit_nid]));
    if (!array_intersect($unit_condominiums, $allowed)) {
      return NULL;
    }
  }

  $payment_nids = db_select('field_data_field_vivienda', 'v')
    ->fields('v', ['entity_id'])
    ->condition('v.entity_type', 'node')
    ->condition('v.bundle', 'pagos')
    ->condition('v.deleted', 0)
    ->condition('v.field_vivienda_target_id', $unit_nid)
    ->execute()
    ->fetchCol();
  if (!$payment_nids) {
    return NULL;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
  $json = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['billing_snapshot'])
    ->condition('r.payment_nid', array_map('intval', $payment_nids), 'IN')
    ->condition('r.status', MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED, '<>')
    ->orderBy('r.created', 'DESC')
    ->orderBy('r.id', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchField();
  if ($json === FALSE || $json === NULL) {
    return NULL;
  }

  return myapi_payment_billing_decode_snapshot($json);
}

/**
 * The six billing values of a stored receipt snapshot.
 *
 * @param string $json
 *   The billing_snapshot column.
 *
 * @return array
 *   The six keys as strings; a missing or non-scalar key is ''.
 */
function myapi_payment_billing_decode_snapshot($json) {
  $snapshot = json_decode((string) $json, TRUE);
  $values = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $value = is_array($snapshot) ? ($snapshot[$key] ?? '') : '';
    $values[$key] = is_scalar($value) ? (string) $value : '';
  }
  return $values;
}

/**
 * Validates the billing block: all or nothing, then the SPEC 142 rules.
 *
 * Nothing to check when the form had no block, or when the payment already
 * has a receipt: the block is disabled then and its values are ignored on
 * save. Each error is set on its own field.
 *
 * @param object $node
 *   The node built from the submitted form.
 * @param array $form
 *   The node form.
 * @param array $form_state
 *   The form state.
 */
function myapi_payment_billing_validate($node, $form, &$form_state) {
  if (!isset($node->myapi_billing) || !is_array($node->myapi_billing)) {
    return;
  }
  if (!empty($node->nid) && myapi_payment_billing_has_receipt((int) $node->nid)) {
    return;
  }
  if (myapi_payment_billing_is_untouched($node->myapi_billing)) {
    return;
  }

  foreach (myapi_payment_billing_errors($node->myapi_billing) as $key => $message) {
    form_set_error('myapi_billing][' . $key, $message);
  }
}

/**
 * The errors of a submitted billing block, per field.
 *
 * Empty block: no errors. Any value: the six are required and each one is
 * checked with myapi_billing_validators(), the rules of the billing data
 * endpoint.
 *
 * @param array $submitted
 *   The 'myapi_billing' values.
 *
 * @return array
 *   Key => message. Empty when the block may be saved.
 */
function myapi_payment_billing_errors(array $submitted) {
  $values = myapi_payment_billing_trim($submitted);
  if (!array_filter($values, 'strlen')) {
    return [];
  }

  module_load_include('inc', 'myapi', 'includes/myapi.request');
  $fields = myapi_payment_billing_fields();
  $validators = myapi_billing_validators();
  $errors = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $label = $fields[$key]['label'];
    if ($values[$key] === '') {
      $errors[$key] = $label . ' es obligatorio si rellena los datos de facturación.';
      continue;
    }
    $result = $validators[$key]($values[$key]);
    if (!$result['ok']) {
      $errors[$key] = $result['error_code'] === 'field_too_long'
        ? $label . ': máximo ' . $fields[$key]['maxlength'] . ' caracteres.'
        : $fields[$key]['invalid'];
    }
  }
  return $errors;
}

/**
 * The six submitted values, trimmed, in MYAPI_PAYMENT_BILLING_KEYS order.
 *
 * @param array $submitted
 *   The 'myapi_billing' values.
 *
 * @return array
 *   Key => trimmed string; a missing or non-string value is ''.
 */
function myapi_payment_billing_trim(array $submitted) {
  $values = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $value = $submitted[$key] ?? '';
    $values[$key] = is_string($value) ? trim($value) : '';
  }
  return $values;
}

/**
 * The six fields of the block: label, maximum length and invalid message.
 *
 * @return array
 *   Key => ['label', 'maxlength', 'invalid'], in MYAPI_PAYMENT_BILLING_KEYS
 *   order.
 */
function myapi_payment_billing_fields() {
  return [
    'first_name' => [
      'label'     => 'Nombres',
      'maxlength' => 128,
      'invalid'   => 'Nombres: contiene caracteres no permitidos.',
    ],
    'last_name' => [
      'label'     => 'Apellidos',
      'maxlength' => 128,
      'invalid'   => 'Apellidos: contiene caracteres no permitidos.',
    ],
    'document_number' => [
      'label'     => 'Cédula o RUC',
      'maxlength' => 13,
      'invalid'   => 'Cédula o RUC: debe tener 10 dígitos (cédula) o 13 (RUC), sin espacios ni guiones.',
    ],
    'email' => [
      'label'     => 'Correo electrónico',
      'maxlength' => 254,
      'invalid'   => 'Correo electrónico: no es una dirección válida.',
    ],
    'address' => [
      'label'     => 'Dirección',
      'maxlength' => 255,
      'invalid'   => 'Dirección: contiene caracteres no permitidos.',
    ],
    'phone' => [
      'label'     => 'Teléfono',
      'maxlength' => 20,
      'invalid'   => 'Teléfono: entre 7 y 20 caracteres, solo dígitos, espacios, + o -.',
    ],
  ];
}

/**
 * The billing row of a payment.
 *
 * A failed read (the table does not exist until `drush updb` runs
 * myapi_update_7055()) is logged and answered as "no row". This function is
 * reached from myapi_payment_notify_recipients() inside node_save(), so an
 * exception here would roll back every payment completed in that window.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return array|null
 *   The six keys as strings, or NULL when the payment has no row or it could
 *   not be read.
 */
function myapi_payment_billing_load($payment_nid) {
  try {
    $row = db_select('myapi_payment_billing_data', 'b')
      ->fields('b', MYAPI_PAYMENT_BILLING_KEYS)
      ->condition('b.payment_nid', (int) $payment_nid)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e, 'Payment billing data read failed for payment @nid: %message', [
      '@nid'     => (int) $payment_nid,
      '%message' => $e->getMessage(),
    ]);
    return NULL;
  }

  if (!$row) {
    return NULL;
  }

  $values = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $values[$key] = (string) ($row[$key] ?? '');
  }
  return $values;
}

/**
 * Writes or deletes the billing row of a payment from a saved node.
 *
 * Only the back office form sets $node->myapi_billing. A node_save() without
 * that property (the API, the bot, drush, the Rule's re-save) leaves the row
 * alone. With the property:
 *
 * - the six values present: the row is merged, trimmed, with the current user
 *   as the operator;
 * - the six values equal to the app's data the form loaded (SPEC 148):
 *   nothing;
 * - the six values empty: the row is deleted;
 * - anything in between: nothing, because the form validation already refused
 *   it.
 *
 * A payment that already has a receipt is never touched: an issued receipt
 * does not change (SPEC 142).
 *
 * A database failure is logged and swallowed, so it never stops the payment
 * from being saved (SPEC 144, risks).
 *
 * @param object $node
 *   The 'pagos' node, with its nid already assigned.
 */
function myapi_payment_billing_save_from_node($node) {
  if (!isset($node->myapi_billing) || !is_array($node->myapi_billing) || empty($node->nid)) {
    return;
  }

  // SPEC 148: the app's data, loaded by the form and sent back unchanged, is
  // not the operator's.
  if (myapi_payment_billing_is_untouched($node->myapi_billing)) {
    return;
  }

  $values = myapi_payment_billing_trim($node->myapi_billing);
  $filled = count(array_filter($values, 'strlen'));
  if ($filled !== 0 && $filled !== count(MYAPI_PAYMENT_BILLING_KEYS)) {
    return;
  }

  $payment_nid = (int) $node->nid;

  try {
    if (myapi_payment_billing_has_receipt($payment_nid)) {
      return;
    }

    if ($filled === 0) {
      myapi_payment_billing_delete($payment_nid);
      return;
    }

    $created = db_select('myapi_payment_billing_data', 'b')
      ->fields('b', ['created'])
      ->condition('b.payment_nid', $payment_nid)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    db_merge('myapi_payment_billing_data')
      ->key(['payment_nid' => $payment_nid])
      ->fields($values + [
        'uid'     => (int) ($GLOBALS['user']->uid ?? 0),
        'created' => ($created !== FALSE && $created !== NULL) ? (int) $created : REQUEST_TIME,
        'changed' => REQUEST_TIME,
      ])
      ->execute();
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e, 'Payment billing data write failed for payment @nid: %message', [
      '@nid'     => $payment_nid,
      '%message' => $e->getMessage(),
    ]);
  }
}

/**
 * Deletes the billing row of a payment, if any.
 *
 * A database failure is logged and swallowed, like the save: it never stops
 * the payment from being saved or deleted.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 */
function myapi_payment_billing_delete($payment_nid) {
  try {
    db_delete('myapi_payment_billing_data')
      ->condition('payment_nid', (int) $payment_nid)
      ->execute();
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e, 'Payment billing data delete failed for payment @nid: %message', [
      '@nid'     => (int) $payment_nid,
      '%message' => $e->getMessage(),
    ]);
  }
}

/**
 * The user who owns the billing email of a payment, if any.
 *
 * The account whose mail matches the payment row's email, case-insensitively,
 * that is active and is an owner or occupant of the payment's unit. None, or
 * more than one, means there is no owner.
 *
 * Resolved every time and never stored: a resident who changes their email or
 * leaves the unit stops being the owner, and the caller falls back to its
 * usual rule.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 * @param int $unit_nid
 *   The payment's unit (vivienda) node id.
 *
 * @return int|null
 *   The owner's uid, or NULL.
 */
function myapi_payment_billing_owner_uid($payment_nid, $unit_nid) {
  $billing = myapi_payment_billing_load($payment_nid);
  if ($billing === NULL || $billing['email'] === '') {
    return NULL;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
  $member_uids = myapi_unit_member_uids([(int) $unit_nid], 'todos');
  if (!$member_uids) {
    return NULL;
  }

  $email = drupal_strtolower($billing['email']);
  $matches = [];
  foreach (user_load_multiple($member_uids) as $account) {
    if ((int) $account->status === 1
      && isset($account->mail) && is_string($account->mail)
      && drupal_strtolower($account->mail) === $email) {
      $matches[] = (int) $account->uid;
    }
  }

  return count($matches) === 1 ? $matches[0] : NULL;
}

/**
 * Whether a payment already has a receipt row, in any status.
 *
 * Asked through myapi_payment_receipt_current(), the reader the block already
 * uses for the disabled state, so both decide "has a receipt" the same way.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return bool
 */
function myapi_payment_billing_has_receipt($payment_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  return (bool) myapi_payment_receipt_current((int) $payment_nid);
}

<?php
// Webhook de Stripe: avisa por correo de cada compra completada y avisa al cliente cuando su pedido avanza.
// En el panel de Stripe: endpoint https://getmenutab.com/api/webhook.php, eventos
// checkout.session.completed y customer.subscription.updated.
require __DIR__ . '/_lib.php';
$cfg = cfg();
$payload = file_get_contents('php://input');
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

// Verificación de la firma (esquema v1 de Stripe, tolerancia de 5 minutos)
$parts = [];
foreach (explode(',', $sig) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $parts[$k][] = $v; }
$ts = (int)($parts['t'][0] ?? 0);
$expected = hash_hmac('sha256', $ts . '.' . $payload, $cfg['webhook_secret']);
$valid = $ts && abs(time() - $ts) < 300 && array_filter($parts['v1'] ?? [], fn($s) => hash_equals($expected, $s));
if (!$valid) { http_response_code(400); exit; }

$event = json_decode($payload, true);
$obj = $event['data']['object'] ?? [];
// Solo los pagos de la web de menutab (la cuenta de Stripe la usan también otros negocios)
if (($event['type'] ?? '') === 'checkout.session.completed' && ($obj['metadata']['source'] ?? '') === 'menutab') {
  $s = $obj;
  $m = $s['metadata'] ?? [];
  $amount = number_format(($s['amount_total'] ?? 0) / 100, 2);
  $body = "Nueva compra en getmenutab.com\n\n"
    . 'Restaurante: ' . ($m['restaurant'] ?? '-') . "\n"
    . 'Contacto: ' . ($m['contact'] ?? '-') . ' · ' . ($m['phone'] ?? '-') . "\n"
    . 'Correo: ' . ($s['customer_details']['email'] ?? '-') . "\n"
    . 'Plan: ' . ($m['plan'] ?? '-') . "\n"
    . "Cobrado hoy: \$$amount\n"
    . 'Sesión: ' . ($s['id'] ?? '-') . "\n";
  $subject = '=?UTF-8?B?' . base64_encode('Nueva compra: ' . ($m['restaurant'] ?? '')) . '?=';
  if (!mail($cfg['notify_to'], $subject, $body, "From: menutab <{$cfg['notify_from']}>\r\nContent-Type: text/plain; charset=UTF-8")) {
    error_log('menutab webhook: no se pudo enviar el aviso de compra ' . ($s['id'] ?? '-'));
  }
  // Al cliente: bienvenida con su enlace a «Mi pedido»
  $to = $s['customer_details']['email'] ?? '';
  if ($to && !empty($s['subscription'])) {
    mail_access($to, ($s['locale'] ?? '') === 'es' ? 'es' : 'en', [['sub' => $s['subscription'], 'restaurant' => $m['restaurant'] ?? '']], true);
  }
}

// El pedido avanza (lo cambiamos nosotros en los metadatos): correo al cliente con su enlace.
// No se avisa de lo que hizo el propio cliente (cambia «answered») ni de «Menú recibido» (lo provoca él al subir).
if (($event['type'] ?? '') === 'customer.subscription.updated' && ($obj['metadata']['source'] ?? '') === 'menutab') {
  $m = $obj['metadata'];
  $prev = $event['data']['previous_attributes']['metadata'] ?? null;
  $changed = fn($k) => is_array($prev) && array_key_exists($k, $prev) && (string)$prev[$k] !== (string)($m[$k] ?? '');
  $kind = null;
  if (is_array($prev) && !$changed('answered')) {
    $stage = $m['stage'] ?? '';
    if ($changed('stage') && in_array($stage, ['proposals', 'preparing', 'shipped', 'live'], true)) $kind = $stage;
    elseif ($stage === 'changes' && ($m['review'] ?? '') === 'client' && ($changed('review') || $changed('round'))) $kind = 'version';
  }
  if ($kind) {
    $sub = (string)$obj['id'];
    // Stripe puede repetir un evento: un correo por paso y ronda
    $key = $kind . ':' . order_round($m);
    if ((order_meta($sub)['notified'] ?? '') !== $key) {
      $to = customer_email((string)$obj['customer']);
      if ($to && mail_stage($to, ($m['lang'] ?? 'en') === 'es' ? 'es' : 'en', $sub, $m, $kind)) order_meta($sub, ['notified' => $key]);
      elseif ($to) error_log("menutab webhook: no se pudo avisar al cliente ($kind) del pedido $sub");
    }
  }
}
http_response_code(200);

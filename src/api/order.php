<?php
// «Mi pedido»: acceso por enlace, estado del pedido, «no tengo logo» y portal de pagos de Stripe.
// Peticiones POST con JSON: { action, … }. Ver _lib.php para el modelo (el pedido = la suscripción).
require __DIR__ . '/_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['ok' => false]);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$action = (string)($in['action'] ?? '');
$lang = ($in['lang'] ?? 'en') === 'es' ? 'es' : 'en';

// Pide el enlace por correo. Siempre responde lo mismo, exista o no el correo (no revela clientes).
if ($action === 'login') {
  $email = filter_var(trim((string)($in['email'] ?? '')), FILTER_VALIDATE_EMAIL);
  if (!$email) out(422, ['ok' => false, 'error' => 'email']);
  if (!empty($in['website'])) out(200, ['ok' => true]); // trampa para bots

  // Un correo por dirección cada 2 minutos
  $root = rtrim(cfg()['upload_dir'] ?? dirname(__DIR__, 2) . '/menutab-uploads', '/');
  $th = "$root/.throttle";
  if (!is_dir($th)) @mkdir($th, 0750, true);
  $mark = "$th/" . sha1(strtolower($email));
  if (is_file($mark) && time() - filemtime($mark) < 120) out(200, ['ok' => true]);
  @touch($mark);

  $orders = [];
  [$code, $customers] = stripe('GET', 'customers', ['email' => $email, 'limit' => 20]);
  foreach ($code === 200 ? $customers['data'] : [] as $c) {
    [$code, $subs] = stripe('GET', 'subscriptions', ['customer' => $c['id'], 'status' => 'all', 'limit' => 20]);
    foreach ($code === 200 ? $subs['data'] : [] as $s) {
      if (($s['metadata']['source'] ?? '') === 'menutab') $orders[] = ['sub' => $s['id'], 'restaurant' => $s['metadata']['restaurant'] ?? ''];
    }
  }
  if ($orders) mail_access($email, $lang, $orders);
  out(200, ['ok' => true]);
}

// Vuelta del pago: la sesión de Stripe da paso a su pedido
if ($action === 'session') {
  $sid = (string)($in['session_id'] ?? '');
  if (!preg_match('/^cs_(test|live)_[A-Za-z0-9]{10,250}$/', $sid)) out(422, ['ok' => false, 'error' => 'session']);
  [$code, $s] = stripe('GET', "checkout/sessions/$sid");
  if ($code !== 200 || ($s['status'] ?? '') !== 'complete' || ($s['metadata']['source'] ?? '') !== 'menutab' || empty($s['subscription'])) {
    out(404, ['ok' => false, 'error' => 'not found']);
  }
  out(200, ['ok' => true, 'token' => access_token($s['subscription'])]);
}

// A partir de aquí, con enlace de acceso válido
$sub = access_sub((string)($in['token'] ?? ''));
if (!$sub) out(401, ['ok' => false, 'error' => 'token']);
$s = subscription($sub);
if (!$s) out(401, ['ok' => false, 'error' => 'token']);
$m = $s['metadata'];

if ($action === 'get') {
  $stage = in_array($m['stage'] ?? '', STAGES, true) ? $m['stage'] : 'paid';
  // Con lo obligatorio recibido, el pedido pasa solo a «Menú recibido»
  if ($stage === 'paid' && order_complete($sub)) $stage = 'received';
  $url = (string)($m['proposal_url'] ?? '');
  out(200, ['ok' => true, 'token' => access_token($sub), 'order' => [
    'restaurant' => $m['restaurant'] ?? '',
    'plan' => $m['plan'] ?? '',
    'created' => $s['start_date'] ?? $s['created'],
    'hardware' => ($m['hardware'] ?? 'ship') === 'own' ? 'own' : 'ship',
    'stage' => $stage,
    'round' => order_round($m),
    'review' => awaiting_client($m),
    'choice' => in_array((int)($m['choice'] ?? 0), [1, 2, 3], true) ? (int)$m['choice'] : 0,
    'tracking' => mb_substr((string)($m['tracking'] ?? ''), 0, 200),
    'eta' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($m['eta'] ?? '')) ? $m['eta'] : '',
    'proposal_url' => preg_match('#^https://#', $url) ? $url : '',
    'active' => in_array($s['status'], ['active', 'trialing', 'past_due'], true),
    'past_due' => $s['status'] === 'past_due',
    'files' => order_files($sub),
    'no_logo' => !empty(order_meta($sub)['no_logo']),
  ]]);
}

if ($action === 'logo') {
  order_meta($sub, ['no_logo' => !empty($in['no_logo'])]);
  advance_if_complete($sub, $s);
  out(200, ['ok' => true, 'complete' => order_complete($sub)]);
}

// Respuesta del cliente a sus propuestas o a una versión nueva: aprobar o pedir ajustes.
// Una ronda = una sola lista con todos los cambios; el diseño incluye 3.
if ($action === 'review') {
  if (!awaiting_client($m)) out(409, ['ok' => false, 'error' => 'state']);
  $decision = (string)($in['decision'] ?? '');
  $stage = $m['stage'];
  $choice = (int)($in['proposal'] ?? 0);
  if ($stage === 'proposals' && !in_array($choice, [1, 2, 3], true)) out(422, ['ok' => false, 'error' => 'proposal']);
  $notes = trim(str_replace("\r", '', mb_substr((string)($in['notes'] ?? ''), 0, 4000)));
  $round = order_round($m);

  if ($decision === 'approve') {
    $set = ['stage' => 'preparing', 'review' => '', 'eta' => ''];
  } elseif ($decision === 'changes') {
    if ($notes === '') out(422, ['ok' => false, 'error' => 'notes']);
    // Desde las propuestas empieza la ronda 1; desde una versión nueva, la siguiente (hasta la 3)
    if ($stage === 'changes' && $round >= 3) out(409, ['ok' => false, 'error' => 'rounds']);
    $round = $stage === 'proposals' ? 1 : $round + 1;
    $set = ['stage' => 'changes', 'round' => (string)$round, 'review' => '', 'eta' => ''];
  } else out(422, ['ok' => false, 'error' => 'decision']);

  if ($stage === 'proposals') $set['choice'] = (string)$choice;
  $set['answered'] = (string)time();
  [$code] = stripe('POST', "subscriptions/$sub", ['metadata' => $set]);
  if ($code !== 200) out(502, ['ok' => false, 'error' => 'stripe']);

  // Historial en el pedido y aviso para nosotros
  $meta = order_meta($sub);
  $hist = $meta['history'] ?? [];
  $hist[] = ['at' => date('c'), 'from' => $stage, 'decision' => $decision, 'proposal' => $stage === 'proposals' ? $choice : (int)($m['choice'] ?? 0), 'round' => $decision === 'changes' ? $round : null, 'notes' => $notes];
  order_meta($sub, ['history' => $hist]);

  $email = customer_email((string)$s['customer']);
  $what = $decision === 'approve'
    ? 'Diseño APROBADO' . ($stage === 'proposals' ? " (propuesta $choice)" : '')
    : "Ajustes, ronda $round de 3" . ($stage === 'proposals' ? " (sobre la propuesta $choice)" : '');
  $body = "$what\n\n"
    . 'Restaurante: ' . ($m['restaurant'] ?? '-') . "\n"
    . 'Correo: ' . ($email ?: '-') . "\n"
    . "Pedido: $sub\n"
    . ($notes !== '' ? "\n" . ($decision === 'approve' ? 'Comentario' : 'Cambios pedidos') . ":\n$notes\n" : '')
    . ($decision === 'approve'
      ? "\nSiguiente paso: preparar " . (($m['hardware'] ?? 'ship') === 'own' ? 'la instalación.' : 'y enviar las tablets.')
      : "\nCuando la nueva versión esté lista:\nstripe subscriptions update $sub -d \"metadata[review]=client\" -d \"metadata[proposal_url]=https://…\"");
  if (!send_mail(cfg()['notify_to'] ?? '', "$what: " . ($m['restaurant'] ?? ''), $body, $email)) {
    error_log("order.php: no se pudo enviar el aviso de revisión del pedido $sub");
  }
  out(200, ['ok' => true, 'stage' => $set['stage'], 'round' => $decision === 'changes' ? $round : order_round($m), 'choice' => $stage === 'proposals' ? $choice : (int)($m['choice'] ?? 0)]);
}

// Portal de clientes de Stripe: tarjeta, facturas y datos de facturación (sin cancelar: ver portal_config)
if ($action === 'portal') {
  $params = [
    'customer' => $s['customer'],
    'return_url' => rtrim(cfg()['site_url'], '/') . ($lang === 'es' ? '/es/mi-pedido/' : '/my-order/'),
    'locale' => $lang,
  ];
  if (!empty(cfg()['portal_config'])) $params['configuration'] = cfg()['portal_config'];
  [$code, $p] = stripe('POST', 'billing_portal/sessions', $params);
  if ($code !== 200 || empty($p['url'])) out(502, ['ok' => false, 'error' => 'stripe']);
  out(200, ['ok' => true, 'url' => $p['url']]);
}

out(400, ['ok' => false, 'error' => 'action']);

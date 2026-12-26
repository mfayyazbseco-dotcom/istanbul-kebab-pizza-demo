<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$action = clean_string($_GET['action'] ?? '', 40);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($method === 'GET' && $action === 'bootstrap') {
        bootstrap();
    }
    if ($method === 'GET' && $action === 'menu-image') {
        menu_image();
    }
    if ($method === 'GET' && $action === 'orders') {
        require_admin();
        list_orders();
    }
    if ($method !== 'POST') {
        json_response(['ok' => false, 'error' => 'Metodo non consentito.'], 405);
    }

    require_csrf();
    $data = request_json();

    switch ($action) {
        case 'order':
            create_order($data);
            break;
        case 'login':
            login($data);
            break;
        case 'logout':
            require_admin();
            logout();
            break;
        case 'order-status':
            require_admin();
            update_order_status($data);
            break;
        case 'confirm-payment':
            require_admin();
            confirm_payment($data);
            break;
        case 'menu-save':
            require_admin();
            save_menu_item($data);
            break;
        case 'menu-delete':
            require_admin();
            delete_menu_item($data);
            break;
        case 'menu-price':
            require_admin();
            save_menu_price($data);
            break;
        case 'menu-image-save':
            require_admin();
            save_menu_image($data);
            break;
        case 'menu-image-clear':
            require_admin();
            clear_menu_image($data);
            break;
        case 'settings':
            require_admin();
            save_settings($data);
            break;
        case 'change-credentials':
            change_credentials(require_admin(), $data);
            break;
        default:
            json_response(['ok' => false, 'error' => 'Azione sconosciuta.'], 404);
    }
} catch (Throwable $e) {
    error_log('Istanbul site API error: ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'Qualcosa è andato storto. Riprova.'], 500);
}

function menu_payload(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, name, description, category, price, icon, image IS NOT NULL AS has_image
         FROM menu_items ORDER BY sort_order ASC, name ASC'
    )->fetchAll();
    return array_map(static function (array $row): array {
        $item = [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'category' => (string) $row['category'],
            'price' => (float) $row['price'],
            'icon' => (string) $row['icon'],
        ];
        if (!empty($row['has_image'])) {
            $item['image'] = 'api.php?action=menu-image&id=' . rawurlencode((string) $row['id']);
        }
        return $item;
    }, $rows);
}

function settings_payload(PDO $pdo): array
{
    $rows = $pdo->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
    $settings = ['openingTime' => '12:00', 'closingTime' => '23:00'];
    foreach ($rows as $row) {
        if ($row['setting_key'] === 'opening_time' && valid_time((string) $row['setting_value'])) {
            $settings['openingTime'] = (string) $row['setting_value'];
        }
        if ($row['setting_key'] === 'closing_time' && valid_time((string) $row['setting_value'])) {
            $settings['closingTime'] = (string) $row['setting_value'];
        }
    }
    return $settings;
}

function bootstrap(): void
{
    $pdo = db();
    $admin = current_admin();
    json_response([
        'ok' => true,
        'menu' => menu_payload($pdo),
        'settings' => settings_payload($pdo),
        'auth' => [
            'authenticated' => $admin !== null,
            'username' => $admin['username'] ?? null,
        ],
        'csrfToken' => csrf_token(),
    ]);
}

function menu_image(): void
{
    $id = clean_string($_GET['id'] ?? '', 80);
    $stmt = db()->prepare('SELECT image FROM menu_items WHERE id = ?');
    $stmt->execute([$id]);
    $image = $stmt->fetchColumn();
    if (!is_string($image) || !preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$#', $image, $m)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Immagine non trovata.';
        exit;
    }
    $binary = base64_decode($m[2], true);
    if ($binary === false) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $m[1]);
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $binary;
    exit;
}

function create_order(array $data): void
{
    $customer = clean_string($data['customer'] ?? '', 100);
    $phone = clean_string($data['phone'] ?? '', 40);
    $type = clean_string($data['type'] ?? '', 20);
    $address = clean_string($data['address'] ?? '', 255);
    $note = clean_string($data['note'] ?? '', 255);
    $paymentMethod = clean_string($data['paymentMethod'] ?? 'Cash', 10);
    $allowedSauces = ['Salsa piccante', 'Salsa yogurt', 'Salsa rosso / ketchup', 'Maionese', 'Cipolla'];
    $saucesInput = is_array($data['sauces'] ?? null) ? $data['sauces'] : [];
    $sauces = array_values(array_intersect($allowedSauces, array_map(
        static fn($value) => clean_string($value, 60),
        $saucesInput
    )));

    if ($customer === '' || $phone === '' || !preg_match('/^[+0-9][0-9\s().-]{6,39}$/', $phone)) {
        json_response(['ok' => false, 'error' => 'Inserisci il tuo nome e un numero di telefono valido.'], 422);
    }
    if (!in_array($type, ['Takeaway', 'Delivery'], true)) {
        json_response(['ok' => false, 'error' => 'Scegli asporto o consegna a domicilio.'], 422);
    }
    if ($type === 'Delivery' && $address === '') {
        json_response(['ok' => false, 'error' => 'Inserisci l\'indirizzo di consegna.'], 422);
    }
    if (!in_array($paymentMethod, ['Cash', 'QR'], true)) {
        json_response(['ok' => false, 'error' => 'Scegli un metodo di pagamento.'], 422);
    }

    $itemsInput = is_array($data['items'] ?? null) ? $data['items'] : [];
    if ($itemsInput === [] || count($itemsInput) > 50) {
        json_response(['ok' => false, 'error' => 'Il carrello è vuoto.'], 422);
    }
    $quantities = [];
    foreach ($itemsInput as $line) {
        if (!is_array($line)) continue;
        $id = clean_string($line['id'] ?? '', 80);
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
        if ($id === '' || $quantity === false || $quantity < 1 || $quantity > 99) {
            json_response(['ok' => false, 'error' => 'Un articolo nel carrello non è valido.'], 422);
        }
        $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
        if ($quantities[$id] > 99) {
            json_response(['ok' => false, 'error' => 'La quantità per un articolo è troppo alta.'], 422);
        }
    }

    $pdo = db();
    $ids = array_keys($quantities);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, name, price FROM menu_items WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $menu = [];
    foreach ($stmt->fetchAll() as $row) {
        $menu[(string) $row['id']] = $row;
    }
    if (count($menu) !== count($ids)) {
        json_response(['ok' => false, 'error' => 'Il menu è cambiato. Aggiorna la pagina e riprova.'], 409);
    }

    $total = 0.0;
    $lines = [];
    foreach ($quantities as $id => $quantity) {
        $price = (float) $menu[$id]['price'];
        $total += $price * $quantity;
        $lines[] = ['id' => $id, 'name' => (string) $menu[$id]['name'], 'price' => $price, 'quantity' => $quantity];
    }
    $total = round($total, 2);
    if ($type === 'Delivery' && $total < 10) {
        json_response(['ok' => false, 'error' => 'Per la consegna a domicilio l\'ordine minimo è di €10.'], 422);
    }

    $paymentStatus = $paymentMethod === 'QR' ? 'Awaiting verification' : 'Due on pickup / delivery';
    $pdo->beginTransaction();
    try {
        $orderNumber = null;
        $orderId = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = date('ymd') . '-' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            try {
                $insert = $pdo->prepare(
                    'INSERT INTO orders
                     (order_number, customer, phone, order_type, address, sauces, note, payment_method, payment_status, total, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insert->execute([
                    $candidate, $customer, $phone, $type, $address,
                    json_encode($sauces, JSON_UNESCAPED_UNICODE), $note,
                    $paymentMethod, $paymentStatus, $total, 'New',
                ]);
                $orderNumber = $candidate;
                $orderId = (int) $pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                if ((string) $e->getCode() !== '23000') throw $e;
            }
        }
        if ($orderId === null) throw new RuntimeException('Could not create a unique order number.');
        $itemStmt = $pdo->prepare(
            'INSERT INTO order_items (order_id, menu_item_id, item_name, unit_price, quantity) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($lines as $line) {
            $itemStmt->execute([$orderId, $line['id'], $line['name'], $line['price'], $line['quantity']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    json_response(['ok' => true, 'order' => [
        'id' => $orderId,
        'number' => $orderNumber,
        'customer' => $customer,
        'paymentMethod' => $paymentMethod,
        'total' => $total,
    ]], 201);
}

function login(array $data): void
{
    $username = clean_string($data['username'] ?? '', 50);
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    if ($username === '' || $password === '') {
        json_response(['ok' => false, 'error' => 'Inserisci nome utente e password.'], 422);
    }
    $pdo = db();
    $ipHash = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $attemptStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE ip_hash = ? AND username = ? AND success = 0
           AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)'
    );
    $attemptStmt->execute([$ipHash, $username]);
    if ((int) $attemptStmt->fetchColumn() >= 5) {
        json_response(['ok' => false, 'error' => 'Troppi tentativi non riusciti. Attendi 15 minuti e riprova.'], 429);
    }
    $stmt = $pdo->prepare('SELECT id, username, password_hash FROM admin_users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    $valid = is_array($admin) && password_verify($password, (string) $admin['password_hash']);
    $record = $pdo->prepare('INSERT INTO login_attempts (ip_hash, username, success) VALUES (?, ?, ?)');
    $record->execute([$ipHash, $username, $valid ? 1 : 0]);
    if (!$valid) {
        json_response(['ok' => false, 'error' => 'Nome utente o password errati.'], 401);
    }
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['admin_id'] = (int) $admin['id'];
    $_SESSION['admin_username'] = (string) $admin['username'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    json_response([
        'ok' => true,
        'auth' => ['authenticated' => true, 'username' => (string) $admin['username']],
        'csrfToken' => $_SESSION['csrf_token'],
    ]);
}

function logout(): void
{
    start_secure_session();
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    json_response([
        'ok' => true,
        'auth' => ['authenticated' => false, 'username' => null],
        'csrfToken' => $_SESSION['csrf_token'],
    ]);
}

function list_orders(): void
{
    $pdo = db();
    $orders = $pdo->query(
        'SELECT id, order_number, customer, phone, order_type, address, sauces, note,
                payment_method, payment_status, total, status, created_at
         FROM orders ORDER BY created_at DESC, id DESC LIMIT 200'
    )->fetchAll();
    if ($orders === []) json_response(['ok' => true, 'orders' => []]);
    $ids = array_map(static fn(array $row): int => (int) $row['id'], $orders);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT order_id, menu_item_id, item_name, unit_price, quantity
         FROM order_items WHERE order_id IN ($placeholders) ORDER BY id ASC"
    );
    $stmt->execute($ids);
    $itemsByOrder = [];
    foreach ($stmt->fetchAll() as $item) {
        $itemsByOrder[(int) $item['order_id']][] = [
            'id' => $item['menu_item_id'],
            'name' => (string) $item['item_name'],
            'price' => (float) $item['unit_price'],
            'quantity' => (int) $item['quantity'],
        ];
    }
    $payload = array_map(static function (array $row) use ($itemsByOrder): array {
        $sauces = json_decode((string) $row['sauces'], true);
        return [
            'id' => (int) $row['id'],
            'number' => (string) $row['order_number'],
            'createdAt' => date('d/m/Y, H:i', strtotime((string) $row['created_at'])),
            'customer' => (string) $row['customer'],
            'phone' => (string) $row['phone'],
            'type' => (string) $row['order_type'],
            'address' => (string) $row['address'],
            'sauces' => is_array($sauces) ? $sauces : [],
            'note' => (string) $row['note'],
            'paymentMethod' => (string) $row['payment_method'],
            'paymentStatus' => (string) $row['payment_status'],
            'items' => $itemsByOrder[(int) $row['id']] ?? [],
            'total' => (float) $row['total'],
            'status' => (string) $row['status'],
        ];
    }, $orders);
    json_response(['ok' => true, 'orders' => $payload]);
}

function order_id_from(array $data): int
{
    $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) json_response(['ok' => false, 'error' => 'Ordine non valido.'], 422);
    return (int) $id;
}

function update_order_status(array $data): void
{
    $id = order_id_from($data);
    $status = clean_string($data['status'] ?? '', 20);
    $transitions = ['New' => ['Preparing', 'Cancelled'], 'Preparing' => ['Ready', 'Cancelled']];
    $stmt = db()->prepare('SELECT status FROM orders WHERE id = ?');
    $stmt->execute([$id]);
    $current = $stmt->fetchColumn();
    if (!is_string($current)) json_response(['ok' => false, 'error' => 'Ordine non trovato.'], 404);
    if (!isset($transitions[$current]) || !in_array($status, $transitions[$current], true)) {
        json_response(['ok' => false, 'error' => 'Lo stato di questo ordine non può essere cambiato in questo modo.'], 409);
    }
    $update = db()->prepare('UPDATE orders SET status = ? WHERE id = ? AND status = ?');
    $update->execute([$status, $id, $current]);
    json_response(['ok' => true]);
}

function confirm_payment(array $data): void
{
    $id = order_id_from($data);
    $stmt = db()->prepare(
        "UPDATE orders SET payment_status = 'Confirmed by staff'
         WHERE id = ? AND payment_method = 'QR' AND payment_status = 'Awaiting verification' AND status <> 'Cancelled'"
    );
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'error' => 'Impossibile confermare il pagamento per questo ordine.'], 409);
    }
    json_response(['ok' => true]);
}

function validate_menu_fields(array $data): array
{
    $name = clean_string($data['name'] ?? '', 100);
    $description = clean_string($data['description'] ?? '', 255);
    $category = clean_string($data['category'] ?? '', 60);
    $price = filter_var($data['price'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($name === '' || $description === '' || $category === '' || $price === false || $price < 0.5 || $price > 999) {
        json_response(['ok' => false, 'error' => 'Inserisci nome, descrizione, categoria e un prezzo tra €0.50 e €999.'], 422);
    }
    return [$name, $description, $category, round((float) $price, 2)];
}

function default_icon(string $category): string
{
    return [
        'Pizza' => '🍕',
        'Kebab' => '🥙',
        'Hamburger' => '🍔',
        'Menu' => '🥤',
        'Pollo e contorni' => '🍗',
        'Bibite' => '🥤',
        'Offerte' => '⭐',
    ][$category] ?? '⭐';
}

function save_menu_item(array $data): void
{
    [$name, $description, $category, $price] = validate_menu_fields($data);
    $id = clean_string($data['id'] ?? '', 80);
    $pdo = db();
    if ($id !== '') {
        $stmt = $pdo->prepare('UPDATE menu_items SET name = ?, description = ?, category = ?, price = ? WHERE id = ?');
        $stmt->execute([$name, $description, $category, $price, $id]);
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE id = ?');
            $exists->execute([$id]);
            if ((int) $exists->fetchColumn() === 0) json_response(['ok' => false, 'error' => 'Piatto non trovato.'], 404);
        }
    } else {
        $id = 'menu-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM menu_items')->fetchColumn();
        $stmt = $pdo->prepare(
            'INSERT INTO menu_items (id, name, description, category, price, icon, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, $name, $description, $category, $price, default_icon($category), $sort]);
    }
    json_response(['ok' => true, 'id' => $id, 'menu' => menu_payload($pdo)]);
}

function delete_menu_item(array $data): void
{
    $id = clean_string($data['id'] ?? '', 80);
    $stmt = db()->prepare('DELETE FROM menu_items WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) json_response(['ok' => false, 'error' => 'Piatto non trovato.'], 404);
    json_response(['ok' => true, 'menu' => menu_payload(db())]);
}

function save_menu_price(array $data): void
{
    $id = clean_string($data['id'] ?? '', 80);
    $price = filter_var($data['price'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($id === '' || $price === false || $price < 0.5 || $price > 999) {
        json_response(['ok' => false, 'error' => 'Inserisci un prezzo tra €0.50 e €999.'], 422);
    }
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE menu_items SET price = ? WHERE id = ?');
    $stmt->execute([round((float) $price, 2), $id]);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE id = ?');
    $exists->execute([$id]);
    if ((int) $exists->fetchColumn() === 0) json_response(['ok' => false, 'error' => 'Piatto non trovato.'], 404);
    json_response(['ok' => true, 'menu' => menu_payload($pdo)]);
}

function save_menu_image(array $data): void
{
    $id = clean_string($data['id'] ?? '', 80);
    $image = is_string($data['image'] ?? null) ? $data['image'] : '';
    if ($id === '' || strlen($image) > 300000
        || !preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$#', $image, $m)) {
        json_response(['ok' => false, 'error' => 'Scegli un\'immagine JPG, PNG o WebP più piccola.'], 422);
    }
    $binary = base64_decode($m[2], true);
    if ($binary === false || strlen($binary) > 220000) {
        json_response(['ok' => false, 'error' => 'Scegli un\'immagine più piccola.'], 422);
    }
    $info = @getimagesizefromstring($binary);
    if ($info === false || ($info['mime'] ?? '') !== $m[1]) {
        json_response(['ok' => false, 'error' => 'Quel file non è un\'immagine valida.'], 422);
    }
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE menu_items SET image = ? WHERE id = ?');
    $stmt->execute([$image, $id]);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE id = ?');
    $exists->execute([$id]);
    if ((int) $exists->fetchColumn() === 0) json_response(['ok' => false, 'error' => 'Piatto non trovato.'], 404);
    json_response(['ok' => true, 'menu' => menu_payload($pdo)]);
}

function clear_menu_image(array $data): void
{
    $id = clean_string($data['id'] ?? '', 80);
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE menu_items SET image = NULL WHERE id = ?');
    $stmt->execute([$id]);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE id = ?');
    $exists->execute([$id]);
    if ((int) $exists->fetchColumn() === 0) json_response(['ok' => false, 'error' => 'Piatto non trovato.'], 404);
    json_response(['ok' => true, 'menu' => menu_payload($pdo)]);
}

function save_settings(array $data): void
{
    $opening = clean_string($data['openingTime'] ?? '', 5);
    $closing = clean_string($data['closingTime'] ?? '', 5);
    if (!valid_time($opening) || !valid_time($closing)) {
        json_response(['ok' => false, 'error' => 'Inserisci orari di apertura e chiusura validi.'], 422);
    }
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['opening_time', $opening]);
    $stmt->execute(['closing_time', $closing]);
    json_response(['ok' => true, 'settings' => settings_payload($pdo)]);
}

function change_credentials(array $admin, array $data): void
{
    $currentPassword = is_string($data['currentPassword'] ?? null) ? $data['currentPassword'] : '';
    $newUsername = clean_string($data['newUsername'] ?? '', 60);
    $newPassword = is_string($data['newPassword'] ?? null) ? $data['newPassword'] : '';
    $confirmPassword = is_string($data['confirmPassword'] ?? null) ? $data['confirmPassword'] : '';
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $newUsername)) {
        json_response(['ok' => false, 'error' => 'Il nome utente deve avere da 3 a 50 caratteri.'], 422);
    }
    if (strlen($newPassword) < 10 || strlen($newPassword) > 200) {
        json_response(['ok' => false, 'error' => 'La nuova password deve avere almeno 10 caratteri.'], 422);
    }
    if (!hash_equals($newPassword, $confirmPassword)) {
        json_response(['ok' => false, 'error' => 'Le due nuove password non coincidono.'], 422);
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id, username, password_hash FROM admin_users WHERE id = ? LIMIT 1');
    $stmt->execute([$admin['id']]);
    $row = $stmt->fetch();
    if (!is_array($row) || !password_verify($currentPassword, (string) $row['password_hash'])) {
        json_response(['ok' => false, 'error' => 'La password attuale non è corretta.'], 401);
    }
    $taken = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE username = ? AND id <> ?');
    $taken->execute([$newUsername, $admin['id']]);
    if ((int) $taken->fetchColumn() > 0) {
        json_response(['ok' => false, 'error' => 'Questo nome utente è già in uso.'], 409);
    }
    try {
        $update = $pdo->prepare('UPDATE admin_users SET username = ?, password_hash = ? WHERE id = ?');
        $update->execute([$newUsername, password_hash($newPassword, PASSWORD_DEFAULT), $admin['id']]);
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') {
            json_response(['ok' => false, 'error' => 'Questo nome utente è già in uso.'], 409);
        }
        throw $e;
    }
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['admin_id'] = (int) $admin['id'];
    $_SESSION['admin_username'] = $newUsername;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    json_response([
        'ok' => true,
        'message' => 'Nome utente e password aggiornati.',
        'auth' => ['authenticated' => true, 'username' => $newUsername],
        'csrfToken' => $_SESSION['csrf_token'],
    ]);
}

<?php

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => false
]);

session_start();

header('Content-Type: application/json');

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {
        $input = [];
    }

    $email = trim(
        strtolower($input['email'] ?? '')
    );

    $password = (string) (
        $input['password'] ?? ''
    );

    if ($email === '' || $password === '') {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Email and password are required'
        ]);

        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);

        exit;
    }

    $pdo = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=chatbot',
        'chatbot_user',
        'chatbot_password',
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_DEFAULT_FETCH_MODE =>
                PDO::FETCH_ASSOC
        ]
    );

    $stmt = $pdo->prepare(
        'SELECT
            id,
            name,
            email,
            password_hash,
            status
         FROM admins
         WHERE email = ?
         LIMIT 1'
    );

    $stmt->execute([
        $email
    ]);

    $admin = $stmt->fetch();

    if (
        !$admin ||
        $admin['status'] !== 'active' ||
        !password_verify(
            $password,
            $admin['password_hash']
        )
    ) {
        http_response_code(401);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);

        exit;
    }

    session_regenerate_id(true);

    $_SESSION['admin_id'] =
        (int) $admin['id'];

    $_SESSION['admin_name'] =
        $admin['name'];

    $_SESSION['admin_email'] =
        $admin['email'];

    $_SESSION['admin_authenticated'] =
        true;

    echo json_encode([
        'success' => true,
        'message' => 'Login successful',
        'admin' => [
            'id' =>
                (int) $admin['id'],
            'name' =>
                $admin['name'],
            'email' =>
                $admin['email']
        ]
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}

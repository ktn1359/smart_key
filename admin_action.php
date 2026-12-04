<?php

require_once __DIR__ . '/admin_auth.php';

require_once __DIR__ . '/json_storage.php';

require_once __DIR__ . '/database.php';

admin_require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('ERROR;CODE=METHOD_NOT_ALLOWED');
}

admin_verify_csrf();
$storageGate = storage_gate_acquire();

 
$action = isset($_POST['action']) && is_string($_POST['action'])
    ? $_POST['action']
    : '';

if ($action === 'clear_history') {

    $ok = sqlite_clear_device_history();

 
    if (!$ok) {
        http_response_code(500);
        exit('ERROR;CODE=HISTORY_STORAGE_ERROR');
    }

    header('Location: view.php');
    exit;
}

if ($action === 'clear') {

    $mac = isset($_POST['mac']) && is_string($_POST['mac'])
        ? strtoupper(trim($_POST['mac']))
        : '';

    if (!preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $mac)) {
        http_response_code(400);
        exit('ERROR;CODE=BAD_MAC');
    }

    $result = sqlite_admin_update_device_commands(
        $mac,
        'clear'
    );

    switch ($result['status']) {

        case 'OK':
            header('Location: view.php');
            exit;

        case 'DEVICE_NOT_FOUND':
            http_response_code(404);
            exit('ERROR;CODE=DEVICE_NOT_FOUND');

        case 'DEVICE_STALE':
            http_response_code(409);
            exit('ERROR;CODE=DEVICE_STALE;AGE=' . $result['age']);

        default:
            http_response_code(500);
            exit('ERROR;CODE=SQLITE_COMMAND_ERROR');
    }
}


if ($action === 'set') {

    $mac = isset($_POST['mac']) && is_string($_POST['mac'])
        ? strtoupper(trim($_POST['mac']))
        : '';

    $set = isset($_POST['state']) && is_string($_POST['state'])
        ? trim($_POST['state'])
        : '';

    if (!preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $mac)) {
        http_response_code(400);
        exit('ERROR;CODE=BAD_MAC');
    }

    if (!preg_match('/^[01]{1,16}$/', $set)) {
        http_response_code(400);
        exit('ERROR;CODE=BAD_STATE');
    }

    $result = sqlite_admin_update_device_commands(
        $mac,
        'set',
        $set
    );

    switch ($result['status']) {

        case 'OK':
            header('Location: view.php');
            exit;

        case 'DEVICE_NOT_FOUND':
            http_response_code(404);
            exit('ERROR;CODE=DEVICE_NOT_FOUND');

        case 'DEVICE_STALE':
            http_response_code(409);
            exit('ERROR;CODE=DEVICE_STALE;AGE=' . $result['age']);

        case 'BAD_STATE_LENGTH':
            http_response_code(400);
            exit('ERROR;CODE=BAD_STATE_LENGTH');

        case 'RELAY_VERSION_EXHAUSTED':
            http_response_code(409);
            exit('ERROR;CODE=RELAY_VERSION_EXHAUSTED');

        default:
            http_response_code(500);
            exit('ERROR;CODE=SQLITE_COMMAND_ERROR');
    }
}

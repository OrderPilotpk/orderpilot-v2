<?php

$state = sys_get_temp_dir().DIRECTORY_SEPARATOR.'orderpilot-p0-gateway-attempts';
$attempt = is_file($state) ? ((int) file_get_contents($state)) + 1 : 1;
file_put_contents($state, (string) $attempt);
header('Content-Type: application/json');
if ($attempt === 1) {
    http_response_code(500);
    echo json_encode(['error' => 'temporary gateway outage']);
    return;
}
echo json_encode(['data' => ['message_id' => 'wamid-p0-retry-success']]);

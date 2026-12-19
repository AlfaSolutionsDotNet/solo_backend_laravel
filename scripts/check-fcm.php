<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$active = config('push.credentials');
$home = getenv('HOME').'/googleCredentials.json';
$default = base_path('config/googleCredentials.json');
echo 'Cached: ', ($app->configurationIsCached() ? 'yes' : 'no'), PHP_EOL;
echo 'Using: ', match ($active) {
    $home => 'home',
    $default => 'default',
    default => 'other',
}, PHP_EOL;
foreach (['active' => $active, 'home' => $home] as $label => $path) {
    echo "$label: ";
    if (!is_string($path) || !str_starts_with($path, '/') || !is_file($path) || !is_readable($path)) {
        echo "missing, invalid path or unreadable\n";
        continue;
    }
    $raw = file_get_contents($path);
    $json = json_decode($raw, true);
    echo strlen($raw), ' bytes, ', json_last_error_msg();
    if (str_starts_with($raw, "\xef\xbb\xbf")) {
        echo ' (UTF-8 BOM)';
    }
    if (json_last_error() === JSON_ERROR_NONE) {
        $valid = ($json['type'] ?? null) === 'service_account'
            && ($json['project_id'] ?? null) === 'solo-e8462'
            && !empty($json['client_email'])
            && is_string($json['private_key'] ?? null)
            && str_starts_with($json['private_key'], '-----BEGIN PRIVATE KEY-----')
            && openssl_pkey_get_private($json['private_key']);
        echo $valid ? ', service account checks passed' : ', check project and service account fields';
    }
    echo PHP_EOL;
}

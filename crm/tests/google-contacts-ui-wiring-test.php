<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

$requiredFiles = [
    $root . '/crm/actions/google-contacts.php',
    $root . '/crm/pages/google-contacts.php',
    $root . '/crm/assets/css/google-contacts.css',
];
foreach ($requiredFiles as $file) {
    if (!file_exists($file)) {
        fwrite(STDERR, "Missing file: {$file}\n");
        exit(1);
    }
}

$indexSource = file_get_contents($root . '/crm/index.php');
if ($indexSource === false) {
    fwrite(STDERR, "Unable to read crm/index.php\n");
    exit(1);
}
if (!str_contains($indexSource, "'google-contacts'")) {
    fwrite(STDERR, "crm/index.php must include 'google-contacts' in allowedPages\n");
    exit(1);
}
if (!str_contains($indexSource, "actions/google-contacts.php")) {
    fwrite(STDERR, "crm/index.php must dispatch google-contacts actions before HTML output\n");
    exit(1);
}
if (!str_contains($indexSource, "assets/css/google-contacts.css")) {
    fwrite(STDERR, "crm/index.php must load assets/css/google-contacts.css\n");
    exit(1);
}

$moreSource = file_get_contents($root . '/crm/pages/more.php');
if ($moreSource === false || !str_contains($moreSource, 'index.php?page=google-contacts')) {
    fwrite(STDERR, "crm/pages/more.php must link to index.php?page=google-contacts\n");
    exit(1);
}
if (!str_contains($moreSource, 'Google Contacts')) {
    fwrite(STDERR, "crm/pages/more.php must include Google Contacts item\n");
    exit(1);
}

$actionSource = file_get_contents($root . '/crm/actions/google-contacts.php');
if ($actionSource === false) {
    fwrite(STDERR, "Unable to read crm/actions/google-contacts.php\n");
    exit(1);
}
foreach (['crmVerifyCsrf', 'save_config', 'test_connection', 'retry_one', 'retry_failed', 'backfill', 'export_vcf'] as $needle) {
    if (!str_contains($actionSource, $needle)) {
        fwrite(STDERR, "crm/actions/google-contacts.php missing expected symbol/action: {$needle}\n");
        exit(1);
    }
}

$pageSource = file_get_contents($root . '/crm/pages/google-contacts.php');
if ($pageSource === false) {
    fwrite(STDERR, "Unable to read crm/pages/google-contacts.php\n");
    exit(1);
}
foreach (['hanrmdn11@gmail.com', 'bridge_url', 'bridge_secret', 'crm-contacts-bridge.gs'] as $needle) {
    if (!str_contains($pageSource, $needle)) {
        fwrite(STDERR, "crm/pages/google-contacts.php missing expected content: {$needle}\n");
        exit(1);
    }
}

echo "google-contacts-ui-wiring-test: OK\n";

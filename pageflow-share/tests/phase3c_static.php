<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};
$read = static function (string $relative) use ($root): string {
    $contents = file_get_contents($root . '/' . $relative);
    if (!is_string($contents)) {
        throw new RuntimeException('Missing Phase 3C artifact: ' . $relative);
    }
    return $contents;
};

$rate = $read('app/Security/RateLimiter.php');
foreach (['login', 'registration', 'recovery', 'comments', 'reactions', 'messages'] as $scope) {
    $check(str_contains($rate, "'{$scope}' =>"), 'rate limiter defines the ' . $scope . ' policy');
}
$check(str_contains($rate, "hash_hmac('sha256'"), 'rate-limit subjects are keyed with HMAC-SHA256');
$check(str_contains($rate, "BEGIN IMMEDIATE"), 'rate-limit windows acquire an atomic SQLite write lock');
$check(str_contains($rate, 'ON CONFLICT(bucket_key_sha256) DO UPDATE'), 'rate-limit bucket reset is a single SQLite upsert');
$check(str_contains($rate, 'expires_at <= :expires_at') && str_contains($rate, 'LIMIT :maximum_rows'), 'rate-limit expiry cleanup is bounded and parameterized');
$check(!str_contains($read('database/migrations/20260717122000_abuse_media.sql'), 'subject'), 'rate-limit schema persists no raw subject column');

$media = implode("\n", [
    $read('app/Media/ImageUploadService.php'),
    $read('app/Media/FfmpegImageProcessor.php'),
    $read('app/Media/StoredImage.php'),
]);
foreach ([
    'UPLOAD_ERR_OK', 'isUploadedFile', 'MAX_ORIGINAL_BYTES', 'FILEINFO_MIME_TYPE',
    'getimagesize', 'MAX_SOURCE_PIXELS', 'hasExactContainer', 'containsActivePayload',
    'random_bytes(16)', "'x+b'", "'originals/'", "'served/'", "'image/png'",
    "'X-Content-Type-Options' => 'nosniff'", "hash_equals(\$candidate['sha256']",
] as $fragment) {
    $check(str_contains($media, $fragment), 'media boundary contains required control: ' . $fragment);
}
$check(
    str_contains($media, 'proc_open(')
        && str_contains($media, '$command = [')
        && str_contains($media, "['bypass_shell' => true]"),
    'FFmpeg is invoked with an argument array and shell bypass'
);
$check(
    preg_match('/\b(?:shell_exec|system|passthru|popen)\s*\(/i', $media) !== 1
        && !str_contains($media, '`'),
    'media foundation contains no shell-string execution sink'
);
$check(
    str_contains($media, "'-map_metadata', '-1'")
        && str_contains($media, "'-frames:v', '1'")
        && str_contains($media, "'-c:v', 'png'")
        && str_contains($media, "'-fs', (string) self::MAX_OUTPUT_BYTES")
        && str_contains($media, "'-protocol_whitelist', 'file,pipe'"),
    'FFmpeg command strips metadata, bounds frames and bytes, fixes PNG output and local protocols'
);
$check(
    str_contains($media, 'MediaUnavailable') && str_contains($media, '!$capability[\'available\']'),
    'media upload fails closed when no safe decoder/re-encoder is available'
);

$migration = $read('database/migrations/20260717122000_abuse_media.sql');
$check(
    substr_count($migration, 'CREATE TABLE ') === 2
        && str_contains($migration, 'CREATE TABLE rate_limit_buckets')
        && str_contains($migration, 'CREATE TABLE media_assets'),
    'Phase 3C migration adds exactly the approved two tables'
);
$check(
    !preg_match('/\b(?:ALTER|DROP|DELETE|UPDATE|INSERT|REPLACE)\b/i', $migration),
    'Phase 3C migration contains no destructive or legacy data rewrite'
);
foreach ([
    'rate_limit_buckets_expiry_idx', 'rate_limit_buckets_scope_window_idx',
    'media_assets_owner_time_idx', 'media_assets_purpose_time_idx',
    "served_mime = 'image/png'", 'FOREIGN KEY (owner_user_id) REFERENCES users(id)',
] as $fragment) {
    $check(str_contains($migration, $fragment), 'Phase 3C migration contains exact contract: ' . $fragment);
}

$runner = $read('bin/pageflow-migrate.php');
$check(
    str_contains($runner, "const PAGEFLOW_ABUSE_MEDIA_MIGRATION = '20260717122000';")
        && str_contains($runner, "'filename' => '20260717122000_abuse_media.sql'")
        && str_contains(
            $runner,
            "'sha256' => '6e890f6c3816f135c1ed81c5940d66277841eaaecdd686b440be3b274ec2a35f'"
        ),
    'ordered runner pins the exact Phase 3C migration identity and checksum'
);
$check(
    substr_count($runner, '--through=20260717122000') === 3
        && !str_contains($runner, 'This registered migration is not yet enabled'),
    'runner usage and apply boundary are enabled through Phase 3C'
);
$check(
    str_contains($runner, '$abuseMediaStatePresent = $rateLimitTableExists && $mediaAssetsTableExists')
        && str_contains($runner, '$abuseMediaStateAbsent = !$rateLimitTableExists && !$mediaAssetsTableExists')
        && str_contains($runner, 'Abuse/media schema and its migration ledger row disagree'),
    'runner reconciles the Phase 3C ledger only with an all-present or all-absent schema state'
);
$check(
    str_contains($runner, 'pageflow_migration_assert_abuse_media_definition')
        && str_contains($runner, "'bucket_key_sha256' => ['TEXT', 0, null, 1]")
        && str_contains($runner, "'served_mime' => ['TEXT', 1, \"'image/png'\", 0]")
        && str_contains($runner, "substr_count(\$tableSql['rate_limit_buckets'], 'check (') !== 8")
        && str_contains($runner, "substr_count(\$tableSql['media_assets'], 'check (') !== 12"),
    'runner independently verifies exact Phase 3C columns and constraint counts'
);
$check(
    str_contains($runner, "PRAGMA foreign_key_list(rate_limit_buckets)")
        && str_contains($runner, "PRAGMA foreign_key_list(media_assets)")
        && str_contains($runner, "'from' => 'owner_user_id'")
        && str_contains($runner, "'to' => 'id'")
        && str_contains($runner, "pageflow_migration_assert_index_set(\$pdo, 'rate_limit_buckets'")
        && str_contains($runner, "pageflow_migration_assert_index_set(\$pdo, 'media_assets'"),
    'runner independently verifies exact Phase 3C foreign-key and complete index sets'
);
$check(
    str_contains($runner, "pageflow_migration_table_exists(\$pdo, 'rate_limit_buckets')")
        && str_contains($runner, "pageflow_migration_table_exists(\$pdo, 'media_assets')")
        && str_contains($runner, 'already exists in partial or unledgered form'),
    'runner rejects every preexisting unledgered Phase 3C partial state'
);
$check(
    str_contains($runner, 'pageflow_migration_legacy_content_tables')
        && str_contains($runner, 'pageflow_migration_capture_legacy_content_manifest')
        && str_contains($runner, 'Existing application content changed during the abuse/media migration')
        && str_contains($runner, 'The abuse/media migration changed the users schema'),
    'runner fingerprints all preexisting content and the users schema around Phase 3C apply'
);
$check(
    str_contains($runner, "SELECT COUNT(*) FROM rate_limit_buckets")
        && str_contains($runner, "SELECT COUNT(*) FROM media_assets")
        && str_contains($runner, 'The abuse/media migration unexpectedly created rows'),
    'runner requires both additive Phase 3C tables to begin empty'
);

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 3C static checks passed: ' . count($passes) . " assertions.\n";

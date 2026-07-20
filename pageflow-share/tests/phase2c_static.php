<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
        return;
    }
    $failures[] = $description;
};

$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    $contents = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
    if (!is_string($contents)) {
        throw new RuntimeException('Required Phase 2C source is unavailable: ' . $relative);
    }
    return $contents;
};

$containsAll = static function (string $source, array $needles): bool {
    foreach ($needles as $needle) {
        if (!str_contains($source, $needle)) {
            return false;
        }
    }
    return true;
};

$methodSource = static function (string $source, string $method): string {
    $pattern = '/\n    public function ' . preg_quote($method, '/')
        . '\b.*?(?=\n    (?:public|private) function |\n}\s*$)/s';
    return preg_match($pattern, $source, $matches) === 1 ? $matches[0] : '';
};

$adminRoutes = [
    'admin_attendence.php' => [
        'actions' => ['attendance.create', 'attendance.update', 'attendance.delete'],
        'intents' => ['admin.attendance.create', 'admin.attendance.update:', 'admin.attendance.delete:'],
        'redirect' => 'admin_attendence.php',
    ],
    'admin_authors.php' => [
        'actions' => ['author.create', 'author.delete'],
        'intents' => ['admin.author.create', 'admin.author.delete:'],
        'redirect' => 'admin_authors.php',
    ],
    'admin_books.php' => [
        'actions' => ['book.create', 'book.update', 'book.delete'],
        'intents' => ['admin.book.create', 'admin.book.update:', 'admin.book.delete:'],
        'redirect' => 'admin_books.php',
    ],
    'admin_messages.php' => [
        'actions' => ['message.reply'],
        'intents' => ['admin.message.reply:'],
        'redirect' => 'admin_messages.php',
    ],
    'admin_news.php' => [
        'actions' => ['news.create', 'news.delete'],
        'intents' => ['admin.news.create', 'admin.news.delete:'],
        'redirect' => 'admin_news.php',
    ],
    'admin_news_edit.php' => [
        'actions' => ['news.update'],
        'intents' => ['admin.news.update:'],
        'redirect' => 'admin_news.php',
    ],
    'delete_user.php' => [
        'actions' => ['account.disable', 'account.enable'],
        'intents' => ['admin.account.disable:', 'admin.account.enable:'],
        'redirect' => 'users.php',
    ],
    'edit_author.php' => [
        'actions' => ['author.update'],
        'intents' => ['admin.author.update:'],
        'redirect' => 'admin_authors.php',
    ],
    'lend.php' => [
        'actions' => ['lend.create', 'lend.update'],
        'intents' => ['admin.lend.create', 'admin.lend.update:'],
        'redirect' => 'lend.php',
    ],
    'sales.php' => [
        'actions' => ['sale.create'],
        'intents' => ['admin.sale.create'],
        'redirect' => 'sales.php',
    ],
    'update_user.php' => [
        'actions' => ['account.update'],
        'intents' => ['admin.account.update:'],
        'redirect' => 'update_user.php?id=',
    ],
];

foreach ($adminRoutes as $route => $contract) {
    $source = $read($route);
    $check(
        str_contains($source, "REQUEST_METHOD")
            && str_contains($source, "['GET', 'POST']")
            && str_contains($source, '405')
            && str_contains($source, 'Allow: GET, POST'),
        $route . ' explicitly permits only GET and POST'
    );
    $check(
        $containsAll($source, $contract['actions'])
            && str_contains($source, "\$_POST['action']")
            && (str_contains($source, 'in_array(') || count($contract['actions']) === 1),
        $route . ' uses an explicit administrator action contract'
    );
    $check(
        $containsAll($source, $contract['intents'])
            && str_contains($source, 'Csrf::validate(')
            && str_contains($source, 'Csrf::rotate()'),
        $route . ' binds CSRF to its action/resource and rotates accepted tokens'
    );
    $check(
        str_contains($source, 'Redirect::afterPost(')
            && str_contains($source, $contract['redirect']),
        $route . ' uses route-local 303 POST/Redirect/GET'
    );
    $check(
        !preg_match('/\$_GET\s*\[[^\]]+\].{0,250}(?:DELETE\s+FROM|UPDATE\s+|INSERT\s+INTO)/is', $source),
        $route . ' contains no query-string mutation path'
    );
    $check(
        !preg_match('/(?:move_uploaded_file|is_uploaded_file|\$_FILES\s*\[[^\]]+\]\s*\[)/i', $source),
        $route . ' performs no file upload or media move'
    );
}

foreach (['users.php', 'admin_list.php'] as $route) {
    $source = $read($route);
    $check(
        str_contains($source, "!== 'GET'")
            && str_contains($source, 'Allow: GET')
            && str_contains($source, '405'),
        $route . ' is a GET-only administrator listing'
    );
    $check(
        !preg_match('/\b(?:INSERT|UPDATE|DELETE)\b/i', $source),
        $route . ' contains no SQL mutation'
    );
}

$deleteUser = $read('delete_user.php');
$check(
    str_contains($deleteUser, "if (\$requestMethod === 'GET')")
        && str_contains($deleteUser, "Redirect::toLocal('users.php?notice=status-actions-require-post', 302)")
        && !preg_match('/DELETE\s+FROM\s+users/i', $deleteUser),
    'legacy delete_user GET is inert and accounts are disabled or enabled, never deleted'
);

foreach ([
    'delete_news.php' => 'admin_news.php',
    'admin_branches.php' => 'admin_attendence.php',
] as $route => $destination) {
    $source = $read($route);
    $check(
        str_contains($source, "\$method !== 'GET'")
            && str_contains($source, 'Allow: GET')
            && str_contains($source, "Redirect::toLocal('{$destination}', 302)"),
        $route . ' is an inert GET-only compatibility redirect'
    );
    $check(
        !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO|FROM|[A-Za-z_])/i', $source),
        $route . ' contains no data mutation'
    );
}

$allPhase2cRoutes = array_unique(array_merge(
    array_keys($adminRoutes),
    ['users.php', 'admin_list.php', 'delete_news.php', 'admin_branches.php']
));
foreach ($allPhase2cRoutes as $route) {
    $source = $read($route);
    $check(
        !str_contains($source, "includes/db_connect.php")
            && !preg_match('/\$_POST\s*\[\s*[\'\"](?:admin_id|actor|actor_id|role)[\'\"]\s*\]/i', $source),
        $route . ' uses central bootstrap and never accepts a client-selected actor or role'
    );
}

$legacyDeletionTerms = ['delete_all', 'delete_selected', 'entry_ids[]', "\$_GET['delete']"];
$routeCorpus = implode("\n", array_map($read, $allPhase2cRoutes));
foreach ($legacyDeletionTerms as $term) {
    $check(!str_contains($routeCorpus, $term), 'administrator routes removed legacy bulk/GET mutation term ' . $term);
}
$check(
    !preg_match('/(?:move_uploaded_file|is_uploaded_file|copy\s*\(\s*\$_FILES|file_put_contents\s*\()/i', $routeCorpus),
    'Phase 2C administrator routes contain no upload or direct file-write sink'
);

$publicEntry = $read('app/public_entry.php');
foreach ([
    'admin.php', 'admin_attendence.php', 'admin_authors.php', 'admin_books.php',
    'admin_branches.php', 'admin_list.php', 'admin_messages.php', 'admin_news.php',
    'admin_news_edit.php', 'delete_news.php', 'delete_user.php', 'edit_author.php',
    'lend.php', 'sales.php', 'update_user.php', 'users.php',
] as $route) {
    $check(
        str_contains($publicEntry, "'{$route}' => 'admin'")
            && is_file($root . '/public/' . $route)
            && !is_link($root . '/public/' . $route),
        $route . ' is guarded as administrator-only at the public boundary'
    );
}
$check(
    str_contains($publicEntry, "\$requestMethod === 'POST' ? 303 : 302")
        && str_contains($publicEntry, "http_response_code(403)"),
    'public boundary redirects anonymous POST with 303 and denies authenticated non-admin users'
);

$services = [
    'app/Admin/AccountAdminService.php' => [
        'updateOrdinaryUser', 'setOrdinaryUserStatus', 'replyToMessage',
    ],
    'app/Admin/ContentAdminService.php' => [
        'createAuthor', 'updateAuthor', 'deleteAuthor', 'createNews', 'updateNews', 'deleteNews',
    ],
    'app/Admin/OperationsAdminService.php' => [
        'createBook', 'updateBook', 'deleteBook', 'createLend', 'updateLend',
        'createSale', 'createAttendance', 'updateAttendance', 'deleteAttendance',
    ],
];
foreach ($services as $file => $methods) {
    $source = $read($file);
    foreach ($methods as $method) {
        $body = $methodSource($source, $method);
        $check($body !== '', $file . ' declares ' . $method);
        $check(
            str_contains($body, 'AdminMutationExecutor')
                || str_contains($body, '$this->executor->run(')
                || str_contains($body, '$this->mutations->run('),
            $file . '::' . $method . ' executes inside the administrator transaction boundary'
        );
        $check(
            substr_count($body, '$audit->record(') === 1,
            $file . '::' . $method . ' emits exactly one audit event'
        );
        $check(
            str_contains($body, '->prepare(')
                && !preg_match('/->(?:exec|query)\s*\(\s*[\'\"]\s*(?:INSERT|UPDATE|DELETE)\b/i', $body),
            $file . '::' . $method . ' uses prepared statements for resource writes'
        );
    }
}

$executor = $read('app/Admin/AdminMutationExecutor.php');
$check(
    $containsAll($executor, [
        "BEGIN IMMEDIATE", "SELECT id, name, role, account_status FROM users",
        "AuthorizationPolicy::isActive", "AuthorizationPolicy::hasRole",
        "SELECT COUNT(*) FROM audit_events", "\$auditRowsBefore + 1", "COMMIT", "ROLLBACK",
    ]),
    'administrator executor reloads the actor under a write lock and enforces one atomic audit event'
);
$check(
    !preg_match('/\$_(?:GET|POST|REQUEST|COOKIE)/', $executor),
    'administrator executor accepts no request-global authorization input'
);

$auditLogger = $read('app/Audit/AuditLogger.php');
$check(
    str_contains($auditLogger, 'INSERT INTO audit_events')
        && str_contains($auditLogger, '->prepare(')
        && str_contains($auditLogger, "gmdate('Y-m-d\\TH:i:s\\Z')")
        && str_contains($auditLogger, 'rowCount() !== 1'),
    'audit logger uses a parameterized, exact-row UTC insert'
);
$check(
    preg_match('/password\|passphrase\|secret\|token\|credential\|hash/i', $auditLogger) === 1
        && str_contains($auditLogger, 'JSON_THROW_ON_ERROR'),
    'audit logger rejects sensitive metadata names and requires valid bounded JSON'
);

$migration = $read('database/migrations/20260717110500_audit_events.sql');
foreach ([
    'CREATE TABLE audit_events', 'id INTEGER PRIMARY KEY AUTOINCREMENT',
    'occurred_at_utc TEXT NOT NULL', 'actor_user_id INTEGER NOT NULL',
    'action TEXT NOT NULL', 'resource_type TEXT NOT NULL', 'resource_id TEXT',
    "metadata_json TEXT NOT NULL DEFAULT '{}'", 'FOREIGN KEY (actor_user_id) REFERENCES users(id)',
    'audit_events_actor_time_idx', 'audit_events_resource_idx', 'audit_events_action_time_idx',
] as $fragment) {
    $check(str_contains($migration, $fragment), 'audit migration contains exact fragment: ' . $fragment);
}
$check(
    !preg_match('/\b(?:DROP|ALTER|DELETE|UPDATE|INSERT)\b/i', $migration),
    'audit migration is additive and contains no legacy schema/data rewrite'
);

$runner = $read('bin/pageflow-migrate.php');
$migrationVerifier = $read('tests/phase2c_migration_verify.php');
$check(
    str_contains($runner, 'const PAGEFLOW_MIGRATION_REGISTRY = [')
        && str_contains($runner, "'filename' => '20260717075420_account_status.sql'")
        && str_contains($runner, "'filename' => '20260717110500_audit_events.sql'")
        && str_contains($runner, 'The migration directory does not match the closed migration registry.')
        && str_contains($runner, 'Registered migration checksum mismatch: ')
        && str_contains($runner, 'pageflow_migration_assert_audit_events_definition')
        && str_contains($runner, 'PRAGMA index_xinfo(')
        && str_contains($runner, "['name' => 'occurred_at_utc', 'desc' => 1]")
        && str_contains($runner, "audit_events_actor_time_idx")
        && str_contains($runner, "audit_events_resource_idx")
        && str_contains($runner, "audit_events_action_time_idx"),
    'migration runner has a closed Phase 2C registry and exact audit schema/index validation'
);
$check(
    $containsAll($migrationVerifier, [
        "PAGEFLOW_PHASE2C_MIGRATION_ID = '20260717110500'", 'PRAGMA integrity_check',
        'PRAGMA foreign_key_check', 'PRAGMA user_version', 'legacy_logical_content',
        "['audit_events']", 'PRAGMA index_xinfo(', '(int) $row[\'desc\']',
        'audit_events_actor_time_idx', 'audit_events_resource_idx',
        'audit_events_action_time_idx', 'migration_ledger',
    ]),
    'Phase 2C migration verifier checks additive schema, legacy content, integrity, FK manifest and ledger'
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
echo 'Phase 2C static checks passed: ' . count($passes) . " assertions.\n";

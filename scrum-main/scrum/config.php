<?php
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log(sprintf('Fatal app error at %s:%d: %s', $error['file'], $error['line'], $error['message']));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'The app could not finish loading. Please try again.';
    }
});

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_save_path('/tmp');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', '7200');
    $secureRequest = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0])) === 'https';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secureRequest,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$databasePath = getenv('SQLITE_PATH') ?: dirname(__DIR__) . '/data/scrum.sqlite';
$databaseDir = dirname($databasePath);

try {
    if (!is_dir($databaseDir) && !mkdir($databaseDir, 0775, true) && !is_dir($databaseDir)) {
        throw new RuntimeException('Could not create the data directory.');
    }

    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $hasUsers = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
    if (!$hasUsers) {
        $schema = file_get_contents(__DIR__ . '/database/sqlite-schema.sql');
        if ($schema === false) {
            throw new RuntimeException('Could not load the database schema.');
        }
        $pdo->exec($schema);
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS app_metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $seedVersion = $pdo->query("SELECT value FROM app_metadata WHERE key='demo_seed_version'")->fetchColumn();

    if ($seedVersion !== '2') {
        $pdo->beginTransaction();
        $accounts = [
            'owner@example.com' => ['DemoOwner2026!', 'Demo Product Owner'],
            'master@example.com' => ['DemoMaster2026!', 'Demo Scrum Master'],
            'member@example.com' => ['DemoMember2026!', 'Demo Team Member'],
        ];
        $users = [];
        $findUser = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $insertUser = $pdo->prepare('INSERT INTO users(name,email,password) VALUES(?,?,?)');
        foreach ($accounts as $email => [$password, $name]) {
            $findUser->execute([$email]);
            $id = $findUser->fetchColumn();
            if (!$id) {
                $insertUser->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $id = $pdo->lastInsertId();
            }
            $users[$email] = (int)$id;
        }

        $ownerId = $users['owner@example.com'];
        $findProject = $pdo->prepare('SELECT id FROM projects WHERE owner_id=? AND name=?');
        $findProject->execute([$ownerId, 'Demo Scrum Project']);
        $projectId = $findProject->fetchColumn();
        if (!$projectId) {
            $pdo->prepare('INSERT INTO projects(name,description,owner_id) VALUES(?,?,?)')
                ->execute(['Demo Scrum Project', 'A sample team workspace.', $ownerId]);
            $projectId = $pdo->lastInsertId();
        }
        $projectId = (int)$projectId;

        $memberInsert = $pdo->prepare('INSERT OR IGNORE INTO project_members(project_id,user_id,role) VALUES(?,?,?)');
        $memberInsert->execute([$projectId, $ownerId, 'product_owner']);
        $memberInsert->execute([$projectId, $users['master@example.com'], 'scrum_master']);
        $memberInsert->execute([$projectId, $users['member@example.com'], 'member']);

        $findSprint = $pdo->prepare('SELECT id FROM sprints WHERE project_id=? AND name=?');
        $findSprint->execute([$projectId, 'Demo Sprint']);
        $sprintId = $findSprint->fetchColumn();
        if (!$sprintId) {
            $pdo->prepare('INSERT INTO sprints(project_id,name,goal,start_date,end_date,capacity,status) VALUES(?,?,?,?,?,?,?)')
                ->execute([$projectId, 'Demo Sprint', 'Try the sprint workflow.', date('Y-m-d'), date('Y-m-d', strtotime('+14 days')), 21, 'active']);
            $sprintId = $pdo->lastInsertId();
        }
        $sprintId = (int)$sprintId;

        $findTask = $pdo->prepare('SELECT id FROM tasks WHERE project_id=? AND title=?');
        $insertTask = $pdo->prepare('INSERT INTO tasks(project_id,sprint_id,title,description,priority,points,assignee_id,created_by) VALUES(?,?,?,?,?,?,?,?)');
        $demoTasks = [
            ['Explore the Scrum board', 'Try changing status and logging time.', 3, 3, $users['member@example.com']],
            ['Plan the next improvement', 'Create a backlog task and estimate it.', 2, 5, null],
        ];
        foreach ($demoTasks as [$title, $description, $priority, $points, $assigneeId]) {
            $findTask->execute([$projectId, $title]);
            if (!$findTask->fetchColumn()) {
                $insertTask->execute([$projectId, $sprintId, $title, $description, $priority, $points, $assigneeId, $ownerId]);
            }
        }

        $pdo->prepare('INSERT OR REPLACE INTO app_metadata(key,value) VALUES(?,?)')
            ->execute(['demo_seed_version', '2']);
        $pdo->commit();
    }
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Database startup failed: ' . $error->getMessage());
    http_response_code(500);
    exit('The app could not connect to its local database. Please try again later.');
}

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function redirect_to(string $location): never {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Location: ' . $location, true, 303);
    exit;
}

function flash(string $message = '', string $type = 'info'): ?array {
    if ($message !== '') {
        $_SESSION['flash'] = ['message' => $message, 'type' => $type];
        return null;
    }
    $value = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $value;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function require_user(): array {
    $user = current_user();
    if (!$user) {
        redirect_to('index.php?page=login');
    }
    return $user;
}

function membership(PDO $pdo, int $projectId, int $userId): ?string {
    $statement = $pdo->prepare('SELECT role FROM project_members WHERE project_id=? AND user_id=?');
    $statement->execute([$projectId, $userId]);
    $role = $statement->fetchColumn();
    return $role === false ? null : (string)$role;
}

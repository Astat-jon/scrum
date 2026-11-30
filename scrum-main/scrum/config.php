<?php

/* =========================================
   SQLITE DATABASE
   ========================================= */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
register_shutdown_function(static function () {
    $error = error_get_last();
    $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if ($error && in_array($error['type'], $fatal_types, true)) {
        error_log(sprintf('Fatal application error at %s:%d: %s', $error['file'], $error['line'], $error['message']));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'This page could not be loaded. Please try again.';
    }
});

$database_path = getenv('SQLITE_PATH') ?: dirname(__DIR__) . '/data/scrum.sqlite';
$database_dir = dirname($database_path);

try {
    if (!is_dir($database_dir) && !mkdir($database_dir, 0775, true) && !is_dir($database_dir)) {
        throw new RuntimeException('Unable to create the SQLite data directory.');
    }

    $pdo = new PDO('sqlite:' . $database_path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $has_schema = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
    if (!$has_schema) {
        $pdo->exec(file_get_contents(__DIR__ . '/database/sqlite-schema.sql'));
    }
    $has_metadata = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_metadata'")->fetchColumn();
    if (!$has_metadata) {
        $pdo->exec('CREATE TABLE app_metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    }

    $seed_version = $pdo->query("SELECT value FROM app_metadata WHERE key='demo_seed_version'")->fetchColumn();
    if ($seed_version !== '1') {
        $pdo->beginTransaction();

    $demo_accounts = [
        'owner@example.com' => ['DemoOwner2026!', 'Demo Product Owner'],
        'master@example.com' => ['DemoMaster2026!', 'Demo Scrum Master'],
        'member@example.com' => ['DemoMember2026!', 'Demo Team Member'],
    ];
    $demo_users = [];
    $find_user = $pdo->prepare('SELECT id FROM users WHERE email=?');
    $create_user = $pdo->prepare('INSERT INTO users(name,email,password) VALUES(?,?,?)');

    foreach ($demo_accounts as $email => [$password, $name]) {
        $find_user->execute([$email]);
        $user_id = $find_user->fetchColumn();
        if (!$user_id) {
            $create_user->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $user_id = $pdo->lastInsertId();
        }
        $demo_users[$email] = (int)$user_id;
    }

    $owner_id = $demo_users['owner@example.com'];
    $find_project = $pdo->prepare('SELECT id FROM projects WHERE name=? AND owner_id=?');
    $find_project->execute(['Demo Scrum Project', $owner_id]);
    $project_id = $find_project->fetchColumn();
    if (!$project_id) {
        $pdo->prepare('INSERT INTO projects(name,description,owner_id) VALUES(?,?,?)')
            ->execute(['Demo Scrum Project', 'A sample project for trying the Scrum board.', $owner_id]);
        $project_id = $pdo->lastInsertId();
    }
    $project_id = (int)$project_id;

    $add_member = $pdo->prepare('INSERT OR IGNORE INTO project_members(project_id,user_id,role) VALUES(?,?,?)');
    $add_member->execute([$project_id, $owner_id, 'product_owner']);
    $add_member->execute([$project_id, $demo_users['master@example.com'], 'scrum_master']);
    $add_member->execute([$project_id, $demo_users['member@example.com'], 'member']);

    $find_sprint = $pdo->prepare('SELECT id FROM sprints WHERE project_id=? AND name=?');
    $find_sprint->execute([$project_id, 'Demo Sprint']);
    $sprint_id = $find_sprint->fetchColumn();
    if (!$sprint_id) {
        $pdo->prepare('INSERT INTO sprints(project_id,name,goal,start_date,end_date,capacity,status) VALUES(?,?,?,?,?,?,?)')
            ->execute([
                $project_id,
                'Demo Sprint',
                'Try the task board and sprint workflow.',
                date('Y-m-d'),
                date('Y-m-d', strtotime('+14 days')),
                21,
                'active',
            ]);
        $sprint_id = $pdo->lastInsertId();
    }
    $sprint_id = (int)$sprint_id;

    $find_task = $pdo->prepare('SELECT id FROM tasks WHERE project_id=? AND title=?');
    $add_task = $pdo->prepare('INSERT INTO tasks(project_id,sprint_id,title,description,priority,points,assignee_id,created_by) VALUES(?,?,?,?,?,?,?,?)');
    $demo_tasks = [
        ['Explore the Scrum board', 'Try updating a task status and logging time.', 3, 3, $demo_users['member@example.com']],
        ['Plan the next improvement', 'Add a task and adjust its story points.', 2, 5, null],
    ];
    foreach ($demo_tasks as [$title, $description, $priority, $points, $assignee_id]) {
        $find_task->execute([$project_id, $title]);
        if (!$find_task->fetchColumn()) {
            $add_task->execute([$project_id, $sprint_id, $title, $description, $priority, $points, $assignee_id, $owner_id]);
        }
    }

        $pdo->prepare('INSERT OR REPLACE INTO app_metadata(key,value) VALUES(?,?)')
            ->execute(['demo_seed_version', '1']);
        $pdo->commit();
    }
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Application database initialization failed: ' . $error->getMessage());
    http_response_code(500);
    exit('The service is temporarily unavailable. Please try again later.');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $has_sessions = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_sessions'")->fetchColumn();
    if (!$has_sessions) {
        $pdo->exec('CREATE TABLE app_sessions (id TEXT PRIMARY KEY, data BLOB NOT NULL, updated_at INTEGER NOT NULL)');
    }
    $session_handler = new class($pdo) implements SessionHandlerInterface {
        private PDO $pdo;

        public function __construct(PDO $pdo) {
            $this->pdo = $pdo;
        }

        public function open(string $path, string $name): bool {
            return true;
        }

        public function close(): bool {
            return true;
        }

        public function read(string $id): string|false {
            $statement = $this->pdo->prepare('SELECT data FROM app_sessions WHERE id=? AND updated_at>=?');
            $statement->execute([$id, time() - (int)ini_get('session.gc_maxlifetime')]);
            $data = $statement->fetchColumn();
            return $data === false ? '' : (string)$data;
        }

        public function write(string $id, string $data): bool {
            $statement = $this->pdo->prepare('INSERT INTO app_sessions(id,data,updated_at) VALUES(?,?,?) ON CONFLICT(id) DO UPDATE SET data=excluded.data,updated_at=excluded.updated_at');
            return $statement->execute([$id, $data, time()]);
        }

        public function destroy(string $id): bool {
            $statement = $this->pdo->prepare('DELETE FROM app_sessions WHERE id=?');
            return $statement->execute([$id]);
        }

        public function gc(int $max_lifetime): int|false {
            $statement = $this->pdo->prepare('DELETE FROM app_sessions WHERE updated_at<?');
            return $statement->execute([time() - $max_lifetime]) ? $statement->rowCount() : false;
        }
    };

    session_set_save_handler($session_handler, true);
    $request_is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $request_is_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* =========================================
   LANGUAGE SETTINGS
   ========================================= */

$supported_languages = ['tg', 'ru'];

// Обработка переключения языка
if (isset($_GET['lang'])) {

    $requested_language = $_GET['lang'];

    if (in_array($requested_language, $supported_languages, true)) {
        $_SESSION['lang'] = $requested_language;
    }

    // Возвращаемся на текущую страницу
    $return_url = $_SERVER['HTTP_REFERER'] ?? 'projects.php';

    // Разрешаем переход только на страницы нашего приложения
    $referer_path = parse_url($return_url, PHP_URL_PATH);
    $app_path = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));

    if (
        !$referer_path ||
        strpos($referer_path, $app_path . '/') !== 0
    ) {
        $return_url = 'projects.php';
    }

    header('Location: ' . $return_url);
    exit;
}

// Язык по умолчанию
if (!isset($_SESSION['lang'])) {
    $_SESSION['lang'] = 'tg';
}

$current_language = $_SESSION['lang'];

/* =========================================
   TRANSLATIONS
   ========================================= */

$translations = [

    'tg' => [

        'app_name' => 'ASTAT SCRUM',
        'dashboard' => 'Панели идоракунӣ',
        'projects' => 'Лоиҳаҳо',
        'tasks' => 'Вазифаҳо',
        'backlog' => 'Бэклог',
        'sprints' => 'Спринтҳо',
        'team' => 'Даста',
        'settings' => 'Танзимот',
        'profile' => 'Профил',
        'logout' => 'Баромад',
        'login' => 'Воридшавӣ',
        'register' => 'Сабти ном',
        'language' => 'Забон',
        'save' => 'Сабт кардан',
        'cancel' => 'Бекор кардан',
        'delete' => 'Нест кардан',
        'edit' => 'Таҳрир кардан',
        'create' => 'Эҷод кардан',
        'add' => 'Илова кардан',
        'search' => 'Ҷустуҷӯ',
        'name' => 'Ном',
        'description' => 'Тавсиф',
        'status' => 'Ҳолат',
        'priority' => 'Афзалият',
        'date' => 'Сана',
        'actions' => 'Амалҳо',
        'details' => 'Маълумот',
        'no_data' => 'Маълумот нест',
        'welcome' => 'Хуш омадед',

        'my_projects' => 'Лоиҳаҳои ман',
        'new_project' => 'Лоиҳаи нав',
        'create_project' => 'Эҷоди лоиҳа',
        'project_name' => 'Номи лоиҳа',
        'project_description' => 'Тавсифи лоиҳа',
        'project_owner' => 'Соҳиби маҳсулот',
        'no_projects' => 'Ҳоло лоиҳа нест. Якумро созед.',
        'project_created' => 'Лоиҳа бомуваффақият сохта шуд',

        'new_task' => 'Вазифаи нав',
        'task_name' => 'Номи вазифа',
        'task_description' => 'Тавсифи вазифа',
        'task_status' => 'Ҳолати вазифа',
        'task_priority' => 'Афзалияти вазифа',
        'story_points' => 'Нуқтаҳои Story',
        'assignee' => 'Иҷрокунанда',
        'comments' => 'Шарҳҳо',
        'add_comment' => 'Илова кардани шарҳ',

        'todo' => 'Барои иҷро',
        'in_progress' => 'Дар иҷро',
        'review' => 'Дар санҷиш',
        'done' => 'Иҷрошуда',

        'priority_low' => 'Паст',
        'priority_medium' => 'Миёна',
        'priority_high' => 'Баланд',
        'priority_critical' => 'Ҳатмӣ',

        'role_product_owner' => 'Соҳиби маҳсулот',
        'role_scrum_master' => 'Scrum-master',
        'role_member' => 'Аъзои даста',

        'new_sprint' => 'Спринти нав',
        'sprint_name' => 'Номи спринт',
        'start_date' => 'Санаи оғоз',
        'end_date' => 'Санаи анҷом',
        'sprint_planned' => 'Банақшагирифташуда',
        'sprint_active' => 'Ҷорӣ',
        'sprint_closed' => 'Анҷомёфта',
        'sprint_capacity' => 'Иқтидори спринт',

        'access_denied' => 'Шумо ба ин лоиҳа дастрасӣ надоред',
        'login_required' => 'Аввал ба система ворид шавед',
        'success' => 'Амалиёт бомуваффақият иҷро шуд',
        'error' => 'Хатогӣ рух дод',
    ],

    'ru' => [

        'app_name' => 'ASTAT SCRUM',
        'dashboard' => 'Панель управления',
        'projects' => 'Проекты',
        'tasks' => 'Задачи',
        'backlog' => 'Бэклог',
        'sprints' => 'Спринты',
        'team' => 'Команда',
        'settings' => 'Настройки',
        'profile' => 'Профиль',
        'logout' => 'Выйти',
        'login' => 'Войти',
        'register' => 'Регистрация',
        'language' => 'Язык',
        'save' => 'Сохранить',
        'cancel' => 'Отмена',
        'delete' => 'Удалить',
        'edit' => 'Редактировать',
        'create' => 'Создать',
        'add' => 'Добавить',
        'search' => 'Поиск',
        'name' => 'Название',
        'description' => 'Описание',
        'status' => 'Статус',
        'priority' => 'Приоритет',
        'date' => 'Дата',
        'actions' => 'Действия',
        'details' => 'Информация',
        'no_data' => 'Нет данных',
        'welcome' => 'Добро пожаловать',

        'my_projects' => 'Мои проекты',
        'new_project' => 'Новый проект',
        'create_project' => 'Создать проект',
        'project_name' => 'Название проекта',
        'project_description' => 'Описание проекта',
        'project_owner' => 'Владелец продукта',
        'no_projects' => 'Пока нет проектов. Создайте первый.',
        'project_created' => 'Проект успешно создан',

        'new_task' => 'Новая задача',
        'task_name' => 'Название задачи',
        'task_description' => 'Описание задачи',
        'task_status' => 'Статус задачи',
        'task_priority' => 'Приоритет задачи',
        'story_points' => 'Story Points',
        'assignee' => 'Исполнитель',
        'comments' => 'Комментарии',
        'add_comment' => 'Добавить комментарий',

        'todo' => 'К выполнению',
        'in_progress' => 'В работе',
        'review' => 'На проверке',
        'done' => 'Выполнено',

        'priority_low' => 'Низкий',
        'priority_medium' => 'Средний',
        'priority_high' => 'Высокий',
        'priority_critical' => 'Критический',

        'role_product_owner' => 'Владелец продукта',
        'role_scrum_master' => 'Scrum-мастер',
        'role_member' => 'Участник команды',

        'new_sprint' => 'Новый спринт',
        'sprint_name' => 'Название спринта',
        'start_date' => 'Дата начала',
        'end_date' => 'Дата окончания',
        'sprint_planned' => 'Запланирован',
        'sprint_active' => 'Активный',
        'sprint_closed' => 'Завершён',
        'sprint_capacity' => 'Вместимость спринта',

        'access_denied' => 'У вас нет доступа к этому проекту',
        'login_required' => 'Сначала войдите в систему',
        'success' => 'Операция успешно выполнена',
        'error' => 'Произошла ошибка',
    ],
];

/* =========================================
   TRANSLATION FUNCTION
   ========================================= */

function t($key) {
    global $translations, $current_language;

    return $translations[$current_language][$key]
        ?? $translations['tg'][$key]
        ?? $key;
}

/* =========================================
   ROLES AND STATUSES
   ========================================= */

const ROLES = [
    'product_owner' => 'Соҳиби маҳсулот',
    'scrum_master'  => 'Scrum-master',
    'member'        => 'Аъзои даста',
];

const STATUS = [
    'todo'        => 'Барои иҷро',
    'in_progress' => 'Дар иҷро',
    'review'      => 'Дар санҷиш',
    'done'        => 'Иҷрошуда',
];

const PRIO = [
    1 => 'Паст',
    2 => 'Миёна',
    3 => 'Баланд',
    4 => 'Ҳатмӣ',
];

const POINTS = [1, 2, 3, 5, 8, 13, 21];

const SPRINT_STATUS = [
    'planned' => 'Банақшагирифташуда',
    'active' => 'Ҷорӣ',
    'closed' => 'Анҷомёфта',
];

/* =========================================
   EXISTING FUNCTIONS
   ========================================= */

function e($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function user() {
    return $_SESSION['user'] ?? null;
}

function go($url) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Location: ' . $url, true, 303);
    exit;
}

function need_login() {
    if (!user()) {
        go('login.php');
    }
}

function flash($type = null, $msg = null) {
    if ($type !== null) {
        $_SESSION['flash'] = [$type, $msg];
        return null;
    }

    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    return $f;
}

function need_member($pdo, $pid) {
    $s = $pdo->prepare(
        'SELECT role FROM project_members WHERE project_id=? AND user_id=?'
    );

    $s->execute([$pid, user()['id']]);
    $r = $s->fetchColumn();

    if (!$r) {
        http_response_code(403);
        die(t('access_denied'));
    }

    return $r;
}

function sprint_used($pdo, $sid) {
    $s = $pdo->prepare(
        'SELECT COALESCE(SUM(points),0) FROM tasks WHERE sprint_id=?'
    );

    $s->execute([$sid]);

    return (int)$s->fetchColumn();
}

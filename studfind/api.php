<?php
// api.php - MySQL-backed API for StudFind
header('Content-Type: application/json');
session_start();

require_once __DIR__ . '/db.php'; // provides $pdo

// read JSON body (if any)
$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$action = $_GET['action'] ?? $input['action'] ?? null;

function respond($ok, $msg = '', $data = []) {
    $out = array_merge(['success' => $ok, 'message' => $msg], $data);
    echo json_encode($out);
    exit;
}

switch ($action) {
    case 'register_student':
        $name = trim($input['name'] ?? '');
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';
        $dob = $input['dob'] ?? '';

        if (!$name || !$email || !$password || !$dob) respond(false, 'Missing fields');

        // age validation (server-side)
        $dob_dt = DateTime::createFromFormat('Y-m-d', $dob);
        if (!$dob_dt) respond(false, 'Invalid DOB format');
        $today = new DateTime();
        $age = $today->diff($dob_dt)->y;
        if ($age < 17 || $age > 25) respond(false, "Age must be between 17 and 25. Your age: $age");

        // check existing email
        $stmt = $pdo->prepare("SELECT id FROM students WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) respond(false, 'Email already registered');

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO students (name, email, password, dob) VALUES (?, ?, ?, ?)");
        $stmt->execute([$name, $email, $hash, $dob]);
        $id = $pdo->lastInsertId();

        respond(true, 'Registered', ['user' => ['id' => $id, 'name' => $name, 'email' => $email]]);
        break;

    case 'register_recruiter':
        $company = trim($input['company'] ?? '');
        $contact = trim($input['name'] ?? '');
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';

        if (!$company || !$contact || !$email || !$password) respond(false, 'Missing fields');

        $stmt = $pdo->prepare("SELECT id FROM recruiters WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) respond(false, 'Email already registered');

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO recruiters (company, contact, email, password, website, location) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$company, $contact, $email, $hash, $input['website'] ?? null, $input['location'] ?? null]);
        $id = $pdo->lastInsertId();

        respond(true, 'Recruiter registered', ['user' => ['id' => $id, 'company' => $company, 'email' => $email]]);
        break;

    case 'login_student':
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';
        if (!$email || !$password) respond(false, 'Missing credentials');

        $stmt = $pdo->prepare("SELECT id, name, email, password FROM students WHERE email = ?");
        $stmt->execute([$email]);
        $s = $stmt->fetch();
        if (!$s || !password_verify($password, $s['password'])) respond(false, 'Invalid credentials');

        $_SESSION['student_id'] = $s['id'];
        respond(true, 'ok', ['user' => ['id' => $s['id'], 'name' => $s['name'], 'email' => $s['email']]]);
        break;

    case 'login_recruiter':
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';
        if (!$email || !$password) respond(false, 'Missing credentials');

        $stmt = $pdo->prepare("SELECT id, company, email, password FROM recruiters WHERE email = ?");
        $stmt->execute([$email]);
        $r = $stmt->fetch();
        if (!$r || !password_verify($password, $r['password'])) respond(false, 'Invalid credentials');

        $_SESSION['recruiter_id'] = $r['id'];
        respond(true, 'ok', ['user' => ['id' => $r['id'], 'company' => $r['company'], 'email' => $r['email']]]);
        break;

    case 'post_job':
        $title = trim($input['title'] ?? '');
        $recruiter_id = $input['recruiter_id'] ?? null;
        if (!$title || !$recruiter_id) respond(false, 'Missing fields');

        // get recruiter name (ensure exists)
        $stmt = $pdo->prepare("SELECT company FROM recruiters WHERE id = ?");
        $stmt->execute([$recruiter_id]);
        $recruiter = $stmt->fetchColumn();
        if (!$recruiter) respond(false, 'Invalid recruiter');

        $stmt = $pdo->prepare("INSERT INTO jobs (title, company, recruiter_id, location, salary, description) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$title, $recruiter, $recruiter_id, $input['location'] ?? 'Remote', $input['salary'] ?? null, $input['description'] ?? null]);
        $job_id = $pdo->lastInsertId();
        respond(true, 'Job posted', ['job_id' => $job_id]);
        break;

    case 'get_jobs':
        if (isset($_GET['by_recruiter'])) {
            $rid = $_GET['by_recruiter'];
            $stmt = $pdo->prepare("SELECT * FROM jobs WHERE recruiter_id = ? ORDER BY created_at DESC");
            $stmt->execute([$rid]);
            $jobs = $stmt->fetchAll();
            respond(true, 'ok', ['jobs' => $jobs]);
        }

        if (isset($_GET['id'])) {
            $id = $_GET['id'];
            $stmt = $pdo->prepare("SELECT * FROM jobs WHERE id = ?");
            $stmt->execute([$id]);
            $job = $stmt->fetch();
            if (!$job) respond(false, 'Not found');
            respond(true, 'ok', ['job' => $job]);
        }

        $search = $_GET['search'] ?? '';
        if ($search !== '') {
            $q = '%' . strtolower($search) . '%';
            $stmt = $pdo->prepare("SELECT * FROM jobs WHERE LOWER(title) LIKE ? OR LOWER(company) LIKE ? OR LOWER(description) LIKE ? ORDER BY created_at DESC");
            $stmt->execute([$q, $q, $q]);
        } else {
            $stmt = $pdo->query("SELECT * FROM jobs ORDER BY created_at DESC");
        }
        $jobs = $stmt->fetchAll();
        respond(true, 'ok', ['jobs' => $jobs]);
        break;

    case 'get_job':
        $id = $_GET['id'] ?? null;
        if (!$id) respond(false, 'Missing id');
        $stmt = $pdo->prepare("SELECT * FROM jobs WHERE id = ?");
        $stmt->execute([$id]);
        $job = $stmt->fetch();
        if (!$job) respond(false, 'Not found');
        respond(true, 'ok', ['job' => $job]);
        break;

    case 'apply':
        $student_id = $input['student_id'] ?? null;
        $job_id = $input['job_id'] ?? null;
        if (!$student_id || !$job_id) respond(false, 'Missing data');

        // check duplicate
        $stmt = $pdo->prepare("SELECT id FROM applications WHERE student_id = ? AND job_id = ?");
        $stmt->execute([$student_id, $job_id]);
        if ($stmt->fetch()) respond(false, 'Already applied');

        // fetch student details
        $stmt = $pdo->prepare("SELECT name, email FROM students WHERE id = ?");
        $stmt->execute([$student_id]);
        $stu = $stmt->fetch();
        if (!$stu) respond(false, 'Student not found');

        $stmt = $pdo->prepare("INSERT INTO applications (job_id, student_id, student_name, student_email) VALUES (?, ?, ?, ?)");
        $stmt->execute([$job_id, $student_id, $stu['name'], $stu['email']]);
        respond(true, 'Application submitted');
        break;

    case 'get_applications':
        $job_id = $_GET['job_id'] ?? null;
        if ($job_id) {
            $stmt = $pdo->prepare("SELECT * FROM applications WHERE job_id = ? ORDER BY applied_at DESC");
            $stmt->execute([$job_id]);
            $apps = $stmt->fetchAll();
            respond(true, 'ok', ['apps' => $apps]);
        } else {
            $stmt = $pdo->query("SELECT * FROM applications ORDER BY applied_at DESC");
            $apps = $stmt->fetchAll();
            respond(true, 'ok', ['apps' => $apps]);
        }
        break;

    case 'update_recruiter':
        $rid = $input['recruiter_id'] ?? null;
        if (!$rid) respond(false, 'Missing recruiter id');

        $stmt = $pdo->prepare("UPDATE recruiters SET company = ?, website = ?, location = ? WHERE id = ?");
        $stmt->execute([$input['company'] ?? null, $input['website'] ?? null, $input['location'] ?? null, $rid]);
        respond(true, 'Updated');
        break;

    case 'delete_job':
        $jid = $input['job_id'] ?? null;
        $rid = $input['recruiter_id'] ?? null;
        if (!$jid || !$rid) respond(false, 'Missing data');

        // ensure the recruiter owns the job
        $stmt = $pdo->prepare("DELETE FROM jobs WHERE id = ? AND recruiter_id = ?");
        $stmt->execute([$jid, $rid]);
        if ($stmt->rowCount() > 0) respond(true, 'Deleted');
        respond(false, 'Not found or unauthorized');
        break;

    default:
        respond(false, 'Unknown action: ' . ($action ?? 'none'));
        break;
}

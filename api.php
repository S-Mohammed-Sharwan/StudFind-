<?php
// api.php — MySQL-backed API for StudFind
header('Content-Type: application/json; charset=utf-8');
session_start();

require_once __DIR__ . '/db.php'; // must create $pdo (PDO connection)

/* ---------- helpers ---------- */
function respond($ok, $message = '', $payload = []) {
  echo json_encode(array_merge(['success' => $ok, 'message' => $message], $payload), JSON_UNESCAPED_UNICODE);
  exit;
}

/* read JSON body (if any) */
$input  = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? null);

switch ($action) {

  /* ===================== STUDENT AUTH ===================== */
  case 'register_student': {
    // inputs
    $name    = trim($input['name']    ?? '');
    $email   = strtolower(trim($input['email'] ?? ''));
    $password= $input['password'] ?? '';
    $dob     = trim($input['dob']     ?? '');
    $phone   = trim($input['phone']   ?? '');
    $college = trim($input['college'] ?? '');
    $degree  = trim($input['degree']  ?? '');
    $year    = trim($input['year']    ?? '');
    $skills  = trim($input['skills']  ?? '');
    $about   = trim($input['about']   ?? '');

    // required
    if (!$name || !$email || !$password || !$dob) respond(false, 'Missing fields');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email');

    // age 17–25
    $dob_dt = DateTime::createFromFormat('Y-m-d', $dob);
    if (!$dob_dt) respond(false, 'Invalid DOB format (expected YYYY-MM-DD)');
    $age = $dob_dt->diff(new DateTime('today'))->y; // correct order
    if ($age < 17 || $age > 25) respond(false, "Age must be between 17 and 25. Your age: $age");

    // unique email
    $stmt = $pdo->prepare("SELECT id FROM students WHERE email=?");
    $stmt->execute([$email]);
    if ($stmt->fetch()) respond(false, 'Email already registered');

    // insert ALL student fields (note: column is `password`; backtick `year`)
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $sql = "INSERT INTO students
            (name, email, password, dob, phone, college, degree, `year`, skills, about)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $pdo->prepare($sql)->execute([$name, $email, $hash, $dob, $phone, $college, $degree, $year, $skills, $about]);
    $id = (int)$pdo->lastInsertId();

    $_SESSION['student_id'] = $id;

    // return both 'student' and legacy 'user'
    $student = ['id'=>$id,'name'=>$name,'email'=>$email];
    respond(true, 'Registered', ['student'=>$student, 'user'=>$student]);
  }

  case 'login_student': {
    $email = strtolower(trim($input['email'] ?? ''));
    $password = $input['password'] ?? '';
    if (!$email || !$password) respond(false, 'Missing credentials');

    $stmt = $pdo->prepare("SELECT id, name, email, password FROM students WHERE email=?");
    $stmt->execute([$email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !password_verify($password, $row['password'])) respond(false, 'Invalid credentials');

    $_SESSION['student_id'] = (int)$row['id'];
    $student = ['id'=>(int)$row['id'], 'name'=>$row['name'], 'email'=>$row['email']];
    respond(true, 'ok', ['student'=>$student, 'user'=>$student]);
  }

  /* ===================== RECRUITER AUTH ===================== */
  case 'register_recruiter': {
    $company = trim($input['company'] ?? '');
    $contact = trim($input['name'] ?? '');
    $email   = strtolower(trim($input['email'] ?? ''));
    $password= $input['password'] ?? '';
    $website = $input['website'] ?? null;
    $location= $input['location'] ?? null;

    if (!$company || !$contact || !$email || !$password) respond(false, 'Missing fields');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(false, 'Invalid email');

    $stmt = $pdo->prepare("SELECT id FROM recruiters WHERE email=?");
    $stmt->execute([$email]);
    if ($stmt->fetch()) respond(false, 'Email already registered');

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO recruiters (company, contact, email, password, website, location)
                           VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$company, $contact, $email, $hash, $website, $location]);
    $id = (int)$pdo->lastInsertId();

    $recruiter = ['id'=>$id,'company'=>$company,'email'=>$email];
    respond(true, 'Recruiter registered', ['recruiter'=>$recruiter, 'user'=>$recruiter]);
  }

  case 'login_recruiter': {
    $email = strtolower(trim($input['email'] ?? ''));
    $password = $input['password'] ?? '';
    if (!$email || !$password) respond(false, 'Missing credentials');

    $stmt = $pdo->prepare("SELECT id, company, email, password FROM recruiters WHERE email=?");
    $stmt->execute([$email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !password_verify($password, $row['password'])) respond(false, 'Invalid credentials');

    $_SESSION['recruiter_id'] = (int)$row['id'];
    $recruiter = ['id'=>(int)$row['id'], 'company'=>$row['company'], 'email'=>$row['email']];
    respond(true, 'ok', ['recruiter'=>$recruiter, 'user'=>$recruiter]);
  }

  /* ===================== JOBS ===================== */
  case 'post_job': {
    $title = trim($input['title'] ?? '');
    $recruiter_id = (int)($input['recruiter_id'] ?? 0);
    if (!$title || !$recruiter_id) respond(false, 'Missing fields');

    $stmt = $pdo->prepare("SELECT company FROM recruiters WHERE id=?");
    $stmt->execute([$recruiter_id]);
    $company = $stmt->fetchColumn();
    if (!$company) respond(false, 'Invalid recruiter');

    $stmt = $pdo->prepare("INSERT INTO jobs (title, company, recruiter_id, location, salary, description)
                           VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([
      $title,
      $company,
      $recruiter_id,
      $input['location'] ?? 'Remote',
      $input['salary'] ?? null,
      $input['description'] ?? null
    ]);
    respond(true, 'Job posted', ['job_id' => (int)$pdo->lastInsertId()]);
  }

  case 'get_jobs': {
    if (isset($_GET['by_recruiter'])) {
      $rid = (int)$_GET['by_recruiter'];
      $stmt = $pdo->prepare("SELECT * FROM jobs WHERE recruiter_id=? ORDER BY created_at DESC");
      $stmt->execute([$rid]);
      respond(true, 'ok', ['jobs' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if (isset($_GET['id'])) {
      $id = (int)$_GET['id'];
      $stmt = $pdo->prepare("SELECT * FROM jobs WHERE id=?");
      $stmt->execute([$id]);
      $job = $stmt->fetch(PDO::FETCH_ASSOC);
      if (!$job) respond(false, 'Not found');
      respond(true, 'ok', ['job' => $job]);
    }

    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
      $q = '%'.strtolower($search).'%';
      $stmt = $pdo->prepare("SELECT * FROM jobs
                             WHERE LOWER(title) LIKE ? OR LOWER(company) LIKE ? OR LOWER(description) LIKE ?
                             ORDER BY created_at DESC");
      $stmt->execute([$q, $q, $q]);
      respond(true, 'ok', ['jobs' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } else {
      $stmt = $pdo->query("SELECT * FROM jobs ORDER BY created_at DESC");
      respond(true, 'ok', ['jobs' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }
  }

  case 'get_job': {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) respond(false, 'Missing id');
    $stmt = $pdo->prepare("SELECT * FROM jobs WHERE id=?");
    $stmt->execute([$id]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) respond(false, 'Not found');
    respond(true, 'ok', ['job' => $job]);
  }

  /* ===================== APPLICATIONS ===================== */
  case 'apply': {
    $student_id = (int)($input['student_id'] ?? 0);
    $job_id     = (int)($input['job_id'] ?? 0);
    if (!$student_id || !$job_id) respond(false, 'Missing data');

    // duplicate check
    $stmt = $pdo->prepare("SELECT id FROM applications WHERE student_id=? AND job_id=?");
    $stmt->execute([$student_id, $job_id]);
    if ($stmt->fetch()) respond(false, 'Already applied');

    // table: id, job_id, student_id, created_at (or applied_at)
    $pdo->prepare("INSERT INTO applications (job_id, student_id) VALUES (?, ?)")
        ->execute([$job_id, $student_id]);
    respond(true, 'Application submitted');
  }

  case 'get_applications': {
    $job_id = (int)($_GET['job_id'] ?? 0);
    if (!$job_id) respond(false, 'Missing job_id');

    // COALESCE handles created_at/applied_at differences; also provide both new & legacy keys
    $sql = "SELECT 
              a.id,
              COALESCE(a.applied_at, a.created_at) AS applied_at,
              s.id    AS student_id,
              s.name  AS name,
              s.name  AS student_name,
              s.email AS email,
              s.email AS student_email,
              s.phone AS phone,
              s.college AS college,
              s.degree AS degree,
              s.`year` AS year,
              s.skills AS skills,
              s.about  AS about
            FROM applications a
            JOIN students s ON s.id = a.student_id
            WHERE a.job_id = ?
            ORDER BY COALESCE(a.applied_at, a.created_at) DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$job_id]);
    respond(true, 'ok', ['apps' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
  }

  /* ===================== RECRUITER PROFILE / JOB MGMT ===================== */
  case 'update_recruiter': {
    $rid = (int)($input['recruiter_id'] ?? 0);
    if (!$rid) respond(false, 'Missing recruiter id');
    $stmt = $pdo->prepare("UPDATE recruiters
                           SET company = COALESCE(?, company),
                               website = ?,
                               location = ?
                           WHERE id = ?");
    $stmt->execute([$input['company'] ?? null, $input['website'] ?? null, $input['location'] ?? null, $rid]);
    respond(true, 'Updated');
  }

  case 'delete_job': {
    $jid = (int)($input['job_id'] ?? 0);
    $rid = (int)($input['recruiter_id'] ?? 0);
    if (!$jid || !$rid) respond(false, 'Missing data');
    $stmt = $pdo->prepare("DELETE FROM jobs WHERE id=? AND recruiter_id=?");
    $stmt->execute([$jid, $rid]);
    if ($stmt->rowCount() > 0) respond(true, 'Deleted');
    respond(false, 'Not found or unauthorized');
  }

  default:
    respond(false, 'Unknown action: ' . ($action ?? 'none'));
}

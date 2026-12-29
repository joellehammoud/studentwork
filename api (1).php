<?php
header('Content-Type: application/json');
date_default_timezone_set('Asia/Beirut');

// Wasmer adds these values automatically when the app has a MySQL database
$db = new PDO('mysql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_NAME').';charset=utf8mb4',
  getenv('DB_USERNAME'), getenv('DB_PASSWORD'),
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE IF NOT EXISTS captcha (id INT AUTO_INCREMENT PRIMARY KEY, answer INT NOT NULL)');

function run($sql, $p = []) { global $db; $s = $db->prepare($sql); $s->execute($p); return $s; }
function in($k) { return trim($_REQUEST[$k] ?? ''); }
function out($data) { echo json_encode(['ok' => true, 'data' => $data]); exit; }
function fail($msg) {
  global $db; if ($db->inTransaction()) $db->rollBack();
  echo json_encode(['ok' => false, 'error' => $msg]); exit;
}
function sendCode($to, $code) { // sends through your own Google Apps Script
  $url = getenv('MAIL_URL') . '?' . http_build_query(['key' => getenv('MAIL_KEY'), 'to' => $to, 'code' => $code]);
  return trim((string) file_get_contents($url)) === 'sent';
}
function checkCaptcha() {
  $row = run('SELECT answer FROM captcha WHERE id=?', [in('captcha_id')])->fetch();
  run('DELETE FROM captcha WHERE id=?', [in('captcha_id')]); // one try only
  if (!$row || $row['answer'] != in('captcha')) fail('Wrong CAPTCHA');
}
function user($role) {
  $u = run('SELECT * FROM users WHERE token=? AND token_expires > ?', [in('token'), date('Y-m-d H:i:s')])->fetch();
  if (!$u || $u['role'] !== $role) fail('Please log in');
  return $u;
}

$list = 'SELECT s.id, s.slot_date, s.start_time, s.end_time, j.name subject, t.name tutor, r.name room,
  r.capacity - (SELECT COUNT(*) FROM reservations x JOIN slots y ON y.id=x.slot_id WHERE y.id=s.id) seats_left
  FROM slots s JOIN subjects j ON j.id=s.subject_id JOIN users t ON t.id=s.tutor_id JOIN rooms r ON r.id=s.room_id';
$now = date('Y-m-d H:i:s');

switch (in('action')) {
case 'setup': // creates the tables, works only the first time
  foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__.'/studypass.sql')))) as $q) $db->exec($q);
  out('Tables created');

case 'captcha':
  $a = random_int(1, 9); $b = random_int(1, 9);
  run('INSERT INTO captcha (answer) VALUES (?)', [$a + $b]);
  out(['captcha_id' => $db->lastInsertId(), 'question' => "$a + $b = ?"]);

case 'register':
  checkCaptcha();
  $email = strtolower(in('email'));
  $role = in('role') === 'tutor' ? 'tutor' : 'student';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Invalid email');
  if (!in('name') || strlen(in('password')) < 6) fail('Name and 6+ character password required');
  if (run('SELECT 1 FROM users WHERE email=? AND is_verified=1', [$email])->fetch()) fail('Email already used');
  $code = (string) random_int(100000, 999999);
  run('DELETE FROM users WHERE email=? AND is_verified=0', [$email]);
  run('INSERT INTO users (name,email,password,role,verify_code) VALUES (?,?,?,?,?)',
    [in('name'), $email, password_hash(in('password'), PASSWORD_DEFAULT), $role, $code]);
  if (!sendCode($email, $code)) fail('Could not send email');
  out('Check your email');

case 'verify':
  checkCaptcha();
  $s = run('UPDATE users SET is_verified=1, verify_code=NULL WHERE email=? AND verify_code=?',
    [strtolower(in('email')), in('code')]);
  $s->rowCount() ? out('Verified') : fail('Wrong code');

case 'login':
  checkCaptcha();
  $u = run('SELECT * FROM users WHERE email=? AND is_verified=1', [strtolower(in('email'))])->fetch();
  if (!$u || !password_verify(in('password'), $u['password'])) fail('Wrong email or password');
  $token = bin2hex(random_bytes(32));
  run('UPDATE users SET token=?, token_expires=? WHERE id=?',
    [$token, date('Y-m-d H:i:s', time() + 86400), $u['id']]);
  out(['token' => $token, 'role' => $u['role'], 'name' => $u['name']]);

case 'logout':
  run('UPDATE users SET token=NULL WHERE token=?', [in('token')]); out('Bye');

case 'options':
  out(['subjects' => run('SELECT * FROM subjects')->fetchAll(), 'rooms' => run('SELECT * FROM rooms')->fetchAll()]);

case 'add_subject':
  $u = user('tutor');
  run('INSERT IGNORE INTO tutor_subjects VALUES (?,?)', [$u['id'], in('subject_id')]); out('Saved');

case 'save_slot': // no slot_id = new, with slot_id = edit
  $u = user('tutor'); $id = (int) in('slot_id');
  $d = in('date'); $from = in('start'); $to = in('end');
  if ($from >= $to || "$d $from" <= $now) fail('Choose a valid future time');
  if (!run('SELECT 1 FROM tutor_subjects WHERE tutor_id=? AND subject_id=?', [$u['id'], in('subject_id')])->fetch())
    fail('Add this subject first');
  $db->beginTransaction();
  run('SELECT id FROM rooms FOR UPDATE'); // one save at a time
  if ($id) {
    if (!run('SELECT 1 FROM slots WHERE id=? AND tutor_id=?', [$id, $u['id']])->fetch()) fail('Not your slot');
    if (run('SELECT 1 FROM reservations WHERE slot_id=?', [$id])->fetch()) fail('Already booked, cannot edit');
  }
  if (run('SELECT 1 FROM slots WHERE id<>? AND slot_date=? AND start_time<? AND end_time>? AND (tutor_id=? OR room_id=?)',
      [$id, $d, $to, $from, $u['id'], in('room_id')])->fetch()) fail('Time overlaps (you or the room)');
  $v = [in('subject_id'), in('room_id'), $d, $from, $to];
  if ($id) run('UPDATE slots SET subject_id=?, room_id=?, slot_date=?, start_time=?, end_time=? WHERE id=?', [...$v, $id]);
  else run('INSERT INTO slots (subject_id,room_id,slot_date,start_time,end_time,tutor_id) VALUES (?,?,?,?,?,?)', [...$v, $u['id']]);
  $db->commit(); out('Saved');

case 'delete_slot':
  $u = user('tutor');
  if (run('SELECT 1 FROM reservations WHERE slot_id=?', [in('slot_id')])->fetch()) fail('Already booked, cannot delete');
  run('DELETE FROM slots WHERE id=? AND tutor_id=?', [in('slot_id'), $u['id']]); out('Deleted');

case 'tutor_slots':
  $u = user('tutor');
  $rows = run("$list WHERE s.tutor_id=? ORDER BY slot_date, start_time", [$u['id']])->fetchAll();
  foreach ($rows as &$r) $r['students'] = run('SELECT u.name FROM reservations x JOIN users u ON u.id=x.student_id
    WHERE x.slot_id=?', [$r['id']])->fetchAll(PDO::FETCH_COLUMN);
  out($rows);

case 'search':
  $u = user('student');
  out(run("$list WHERE s.subject_id=? AND s.slot_date BETWEEN ? AND ? AND s.start_time>=? AND s.end_time<=?
    AND CONCAT(s.slot_date,' ',s.start_time)>? AND NOT EXISTS (SELECT 1 FROM reservations m JOIN slots o ON o.id=m.slot_id
    WHERE m.student_id=? AND o.slot_date=s.slot_date AND o.start_time<s.end_time AND o.end_time>s.start_time)
    HAVING seats_left>0 ORDER BY s.slot_date, s.start_time",
    [in('subject_id'), in('date_from'), in('date_to'), in('time_from') ?: '00:00', in('time_to') ?: '23:59', $now, $u['id']])->fetchAll());

case 'book':
  $u = user('student');
  $db->beginTransaction();
  run('SELECT id FROM users WHERE id=? FOR UPDATE', [$u['id']]);
  $s = run('SELECT s.*, r.capacity FROM slots s JOIN rooms r ON r.id=s.room_id WHERE s.id=? FOR UPDATE', [in('slot_id')])->fetch();
  if (!$s || "{$s['slot_date']} {$s['start_time']}" <= $now) fail('Slot not available');
  $taken = run('SELECT COUNT(*) FROM reservations WHERE slot_id=? FOR UPDATE', [$s['id']])->fetchColumn();
  if ($taken >= $s['capacity']) fail('Room is full');
  if (run('SELECT 1 FROM reservations m JOIN slots o ON o.id=m.slot_id WHERE m.student_id=? AND o.slot_date=?
      AND o.start_time<? AND o.end_time>? FOR UPDATE', [$u['id'], $s['slot_date'], $s['end_time'], $s['start_time']])->fetch())
    fail('You already have a session then');
  run('INSERT INTO reservations (slot_id,student_id) VALUES (?,?)', [$s['id'], $u['id']]);
  $db->commit(); out('Ticket booked');

case 'my_tickets':
  $u = user('student');
  out(run("$list JOIN reservations m ON m.slot_id=s.id WHERE m.student_id=? ORDER BY slot_date, start_time", [$u['id']])->fetchAll());

case 'admin':
  user('admin');
  out([
    'tutors' => run("SELECT id, name, email FROM users WHERE role='tutor' AND is_verified=1")->fetchAll(),
    'slots' => run("$list ORDER BY slot_date, start_time")->fetchAll(),
    'history' => run('SELECT u.name student, t.name tutor, j.name subject, r.name room, s.slot_date, s.start_time
      FROM reservations m JOIN users u ON u.id=m.student_id JOIN slots s ON s.id=m.slot_id JOIN users t ON t.id=s.tutor_id
      JOIN subjects j ON j.id=s.subject_id JOIN rooms r ON r.id=s.room_id ORDER BY s.slot_date DESC')->fetchAll(),
    'top' => run("SELECT t.name, COUNT(*) helped FROM reservations m JOIN slots s ON s.id=m.slot_id
      JOIN users t ON t.id=s.tutor_id WHERE CONCAT(s.slot_date,' ',s.end_time)<=?
      GROUP BY t.id, t.name ORDER BY helped DESC LIMIT 5", [$now])->fetchAll(),
  ]);

default: fail('Unknown action');
}

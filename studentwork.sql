-- StudyPass database (import in phpMyAdmin, inside your online database)

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  role ENUM('student','tutor','admin') NOT NULL DEFAULT 'student',
  is_verified TINYINT NOT NULL DEFAULT 0,
  verify_code VARCHAR(6) NULL,
  token VARCHAR(64) NULL,
  token_expires DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE subjects (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE rooms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL,
  capacity INT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE tutor_subjects (
  tutor_id INT NOT NULL,
  subject_id INT NOT NULL,
  PRIMARY KEY (tutor_id, subject_id),
  FOREIGN KEY (tutor_id) REFERENCES users(id),
  FOREIGN KEY (subject_id) REFERENCES subjects(id)
) ENGINE=InnoDB;

CREATE TABLE slots (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tutor_id INT NOT NULL,
  subject_id INT NOT NULL,
  room_id INT NOT NULL,
  slot_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  FOREIGN KEY (tutor_id) REFERENCES users(id),
  FOREIGN KEY (subject_id) REFERENCES subjects(id),
  FOREIGN KEY (room_id) REFERENCES rooms(id)
) ENGINE=InnoDB;

CREATE TABLE reservations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slot_id INT NOT NULL,
  student_id INT NOT NULL,
  UNIQUE (slot_id, student_id),
  FOREIGN KEY (slot_id) REFERENCES slots(id),
  FOREIGN KEY (student_id) REFERENCES users(id)
) ENGINE=InnoDB;

INSERT INTO subjects (name) VALUES ('Math'), ('Programming'), ('Physics');
INSERT INTO rooms (name, capacity) VALUES ('Room A', 3), ('Room B', 5);

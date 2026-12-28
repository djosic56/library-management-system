-- Praćenje korekcija: krugovi, slanja i događaji. Samo nove tablice; postojeće se ne mijenjaju.
-- Smije se pokrenuti više puta.

-- Već postoji online; ovdje samo za baze koje je nemaju.
CREATE TABLE IF NOT EXISTS `book_version` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_book` int(11) NOT NULL,
  `version_tag` varchar(50) NOT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bv_tag` (`id_book`,`version_tag`),
  CONSTRAINT `fk_bv_book_cascade_20251001` FOREIGN KEY (`id_book`) REFERENCES `book` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jedna verzija na pregledu kod autora, od prvog slanja do odgovora.
-- open_book = id_book dok je krug otvoren, NULL kad je zatvoren: knjiga zato ima najviše jedan otvoren krug.
CREATE TABLE IF NOT EXISTS `book_round` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_book` int(11) NOT NULL,
  `id_version` int(11) NOT NULL,
  `phase` varchar(20) NOT NULL DEFAULT 'author',
  `round_no` int(11) NOT NULL,
  `open_book` int(11) DEFAULT NULL,
  `id_contact` int(11) DEFAULT NULL,
  `contact_name` varchar(101) NOT NULL,
  `started_on` date NOT NULL,
  `downloaded_on` date DEFAULT NULL,
  `reminder_days` smallint(5) unsigned NOT NULL DEFAULT 7,
  `snooze_until` date DEFAULT NULL,
  `closed_on` date DEFAULT NULL,
  `outcome` varchar(20) DEFAULT NULL COMMENT 'corrections, approved, superseded, cancelled',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_round_open` (`open_book`),
  UNIQUE KEY `uq_round_no` (`id_book`,`phase`,`round_no`),
  CONSTRAINT `fk_round_book` FOREIGN KEY (`id_book`) REFERENCES `book` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_round_version` FOREIGN KEY (`id_version`) REFERENCES `book_version` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_round_contact` FOREIGN KEY (`id_contact`) REFERENCES `author` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `book_send` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_round` int(11) NOT NULL,
  `kind` varchar(20) NOT NULL COMMENT 'version, renewal, reminder',
  `method` varchar(20) DEFAULT NULL COMMENT 'link, other; NULL za podsjetnik',
  `sent_on` date NOT NULL,
  `body` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_send_round` (`id_round`),
  CONSTRAINT `fk_send_round` FOREIGN KEY (`id_round`) REFERENCES `book_round` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Samo dodavanje: ispravak je novi događaj. operation_id sprječava da isti klik upiše događaj dvaput.
CREATE TABLE IF NOT EXISTS `book_event` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_book` int(11) NOT NULL,
  `id_round` int(11) DEFAULT NULL,
  `type` varchar(30) NOT NULL,
  `happened_on` date NOT NULL,
  `details` text DEFAULT NULL COMMENT 'JSON',
  `user_id` int(10) unsigned DEFAULT NULL,
  `operation_id` char(32) CHARACTER SET ascii DEFAULT NULL,
  `inserted` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_operation` (`operation_id`),
  KEY `idx_event_book` (`id_book`,`id`),
  CONSTRAINT `fk_event_book` FOREIGN KEY (`id_book`) REFERENCES `book` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_event_round` FOREIGN KEY (`id_round`) REFERENCES `book_round` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_event_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

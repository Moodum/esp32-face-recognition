-- Schema for ESP32-CAM face recognition system.
CREATE DATABASE IF NOT EXISTS face_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE face_db;

-- Members (people enrolled in the system).
CREATE TABLE IF NOT EXISTS members (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(64)  NULL UNIQUE,         -- e.g. employee/student id
  name        VARCHAR(255) NOT NULL,
  email       VARCHAR(255) NULL,
  phone       VARCHAR(64)  NULL,
  note        TEXT         NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_members_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One member can have several enrolled face embeddings (different angles/lighting).
CREATE TABLE IF NOT EXISTS face_embeddings (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  member_id   INT NOT NULL,
  embedding   JSON NOT NULL,                    -- L2-normalised float vector
  det_score   FLOAT NULL,
  image_path  VARCHAR(512) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_emb_member FOREIGN KEY (member_id)
    REFERENCES members(id) ON DELETE CASCADE,
  INDEX idx_emb_member (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every recognition attempt coming from an ESP32-CAM device.
CREATE TABLE IF NOT EXISTS recognition_logs (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  member_id    INT NULL,                        -- NULL = unknown / no match
  device_id    VARCHAR(128) NULL,
  similarity   FLOAT NULL,
  matched      TINYINT(1) NOT NULL DEFAULT 0,
  image_path   VARCHAR(512) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_member FOREIGN KEY (member_id)
    REFERENCES members(id) ON DELETE SET NULL,
  INDEX idx_log_member (member_id),
  INDEX idx_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

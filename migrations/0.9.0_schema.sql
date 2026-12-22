-- The whole Lossless and Found database, as of 0.9.0. Existing databases skip this file, so later changes
-- go in new ones, named after their release: see CHANGELOG.md.
-- MySQL 8, utf8mb4. Paths are stored relative to their music folder root.

CREATE TABLE music_folder (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL UNIQUE,
  slug       VARCHAR(100) NOT NULL UNIQUE,        -- '' for the default folder (served at /)
  path       VARCHAR(1000) NOT NULL,
  enabled    TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  library_id VARCHAR(100) NULL,                    -- expected contents of .laf-library
  marker_path VARCHAR(1000) NULL,                  -- where that file is; NULL = directly inside path
  last_good_top_count INT UNSIGNED NULL,           -- top-level folders at the last successful scan
  last_good_scan_at   DATETIME NULL,
  -- main: strict folder layout (folder index, health checks, Subsonic API). extra: any layout
  -- (index built from tags, web player only, no health checks, never in the API).
  kind       ENUM('main','extra') NOT NULL DEFAULT 'main',
  -- One library over several paths: each path is its own music_folder and this groups them (NULL =
  -- a library on its own). The one with the lowest sort_order is the primary: its id is the
  -- library's id, its slug the URL, and it owns the tag index.
  library    VARCHAR(100) NULL,
  local_disk TINYINT(1) NOT NULL DEFAULT 0         -- 1: on the server's own disk, so not expected to be a mount
) ENGINE=InnoDB;

CREATE TABLE cover (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sha1        CHAR(40) NOT NULL UNIQUE,            -- of the source image bytes
  source_path VARCHAR(1000) NOT NULL,              -- relative to music folder root
  music_folder_id INT UNSIGNED NOT NULL,
  embedded    TINYINT(1) NOT NULL DEFAULT 0,       -- extracted from a track's tags
  width       INT UNSIGNED NULL,
  height      INT UNSIGNED NULL,
  source_mtime INT UNSIGNED NOT NULL,
  source_size  BIGINT UNSIGNED NOT NULL,
  generated_at DATETIME NOT NULL,
  FOREIGN KEY (music_folder_id) REFERENCES music_folder(id)
) ENGINE=InnoDB;

CREATE TABLE folder (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  music_folder_id INT UNSIGNED NOT NULL,
  parent_id       INT UNSIGNED NULL,
  path            VARCHAR(1000) NOT NULL,          -- relative; '' is the root
  path_hash       BINARY(20) NOT NULL,             -- sha1(music_folder_id:path), for uniqueness
  name            VARCHAR(500) NOT NULL,
  sort_name       VARCHAR(500) NOT NULL,           -- leading articles stripped, lowercased
  slug            VARCHAR(255) NOT NULL,
  url_path        VARCHAR(1000) NOT NULL,          -- full slug path, e.g. '10cc/bloody-tourists-1978-flac'
  url_hash        BINARY(20) NOT NULL,             -- sha1(url_path)
  mtime           INT UNSIGNED NOT NULL DEFAULT 0,
  own_cover_id    INT UNSIGNED NULL,               -- from this folder's images or its tracks' embedded art
  cover_id        INT UNSIGNED NULL,               -- effective: own, else inherited from the parent's own
  artist_image_id INT UNSIGNED NULL,
  track_count     INT UNSIGNED NOT NULL DEFAULT 0, -- direct children only
  present         TINYINT(1) NOT NULL DEFAULT 1,
  missing_since   DATETIME NULL,
  created_at      DATETIME NOT NULL,
  scanned_at      DATETIME NULL,
  UNIQUE KEY uq_folder_path (path_hash),
  UNIQUE KEY uq_folder_url (url_hash),
  UNIQUE KEY uq_folder_slug (music_folder_id, parent_id, slug),
  KEY ix_folder_parent (parent_id, sort_name),
  KEY ix_folder_created (created_at),
  FOREIGN KEY (music_folder_id) REFERENCES music_folder(id),
  FOREIGN KEY (parent_id) REFERENCES folder(id),
  FOREIGN KEY (own_cover_id) REFERENCES cover(id),
  FOREIGN KEY (cover_id) REFERENCES cover(id),
  FOREIGN KEY (artist_image_id) REFERENCES cover(id)
) ENGINE=InnoDB;

CREATE TABLE folder_slug_old (
  url_hash   BINARY(20) PRIMARY KEY,
  url_path   VARCHAR(1000) NOT NULL,
  folder_id  INT UNSIGNED NOT NULL,
  retired_at DATETIME NOT NULL,
  FOREIGN KEY (folder_id) REFERENCES folder(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE track (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folder_id     INT UNSIGNED NOT NULL,
  filename      VARCHAR(500) NOT NULL,
  size          BIGINT UNSIGNED NOT NULL,
  mtime         INT UNSIGNED NOT NULL,
  suffix        VARCHAR(10) NOT NULL,
  content_type  VARCHAR(60) NOT NULL,
  codec         VARCHAR(30) NULL,
  title         VARCHAR(500) NOT NULL,
  artist        VARCHAR(500) NULL,
  album_artist  VARCHAR(500) NULL,
  album         VARCHAR(500) NULL,
  track_no      SMALLINT UNSIGNED NULL,
  track_total   SMALLINT UNSIGNED NULL,
  disc_no       SMALLINT UNSIGNED NULL,
  disc_total    SMALLINT UNSIGNED NULL,
  year          SMALLINT UNSIGNED NULL,
  original_year SMALLINT UNSIGNED NULL,
  genre         VARCHAR(100) NULL,
  composer      VARCHAR(500) NULL,
  conductor     VARCHAR(255) NULL,
  label         VARCHAR(255) NULL,
  catalog_no    VARCHAR(100) NULL,
  isrc          VARCHAR(20) NULL,
  barcode       VARCHAR(30) NULL,
  compilation   TINYINT(1) NOT NULL DEFAULT 0,
  mb_track_id   CHAR(36) NULL,
  mb_album_id   CHAR(36) NULL,
  mb_artist_id  CHAR(36) NULL,
  rg_track_gain DECIMAL(6,2) NULL,
  rg_track_peak DECIMAL(8,6) NULL,
  rg_album_gain DECIMAL(6,2) NULL,
  rg_album_peak DECIMAL(8,6) NULL,
  artist_sort   VARCHAR(500) NULL,
  album_sort    VARCHAR(500) NULL,
  title_sort    VARCHAR(500) NULL,
  comment       TEXT NULL,
  lyrics        MEDIUMTEXT NULL,
  tags_json     JSON NULL,                         -- every raw tag, multi-values as arrays
  duration_s    INT UNSIGNED NOT NULL DEFAULT 0,
  bitrate_kbps  INT UNSIGNED NULL,
  sample_rate   INT UNSIGNED NULL,
  bit_depth     TINYINT UNSIGNED NULL,
  channels      TINYINT UNSIGNED NULL,
  has_embedded_art TINYINT(1) NOT NULL DEFAULT 0,
  source        ENUM('file','sacd_iso') NOT NULL DEFAULT 'file',
  source_track_no SMALLINT UNSIGNED NULL,
  -- Album order, computed by the scanner: vinyl side and track from the file name, else the
  -- disc and track tags, else the number in the file name, else 0 (then the file name decides).
  sort_key      INT UNSIGNED NOT NULL DEFAULT 0,
  present       TINYINT(1) NOT NULL DEFAULT 1,
  missing_since DATETIME NULL,
  created_at    DATETIME NOT NULL,
  lib_album_id  INT UNSIGNED NULL,                 -- lib_album.id, for extra libraries
  UNIQUE KEY uq_track_file (folder_id, filename(255)),
  KEY ix_track_order (folder_id, disc_no, track_no, filename(100)),
  KEY ix_track_genre (genre),
  KEY ix_track_created (created_at),
  KEY ix_track_sort (folder_id, sort_key, filename(100)),
  KEY ix_track_lib_album (lib_album_id, disc_no, track_no),
  FULLTEXT KEY ft_track (title, artist, album_artist, album, composer, genre, label),
  FOREIGN KEY (folder_id) REFERENCES folder(id)
) ENGINE=InnoDB;

CREATE TABLE album (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folder_id   INT UNSIGNED NOT NULL UNIQUE,
  name        VARCHAR(500) NOT NULL,
  artist      VARCHAR(500) NULL,
  artist_id   INT UNSIGNED NULL,
  year        SMALLINT UNSIGNED NULL,
  genre       VARCHAR(100) NULL,
  cover_id    INT UNSIGNED NULL,
  song_count  INT UNSIGNED NOT NULL DEFAULT 0,
  duration_s  INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,                   -- the oldest file's date
  KEY ix_album_created (created_at),
  KEY ix_album_name (name(100)),
  KEY ix_album_artist (artist_id),
  KEY ix_album_year (year),
  KEY ix_album_genre (genre),
  FULLTEXT KEY ft_album (name, artist),
  FOREIGN KEY (folder_id) REFERENCES folder(id) ON DELETE CASCADE,
  FOREIGN KEY (cover_id) REFERENCES cover(id)
) ENGINE=InnoDB;

CREATE TABLE artist (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(500) NOT NULL,
  name_hash      BINARY(20) NOT NULL UNIQUE,
  sort_name      VARCHAR(500) NOT NULL,
  image_cover_id INT UNSIGNED NULL,
  album_count    INT UNSIGNED NOT NULL DEFAULT 0,
  FULLTEXT KEY ft_artist (name),
  FOREIGN KEY (image_cover_id) REFERENCES cover(id)
) ENGINE=InnoDB;

ALTER TABLE album ADD FOREIGN KEY (artist_id) REFERENCES artist(id) ON DELETE SET NULL;

-- Extra libraries: artists and albums from tags (album artist + album). Rows are never deleted:
-- counts drop to 0 and they disappear from lists.
CREATE TABLE lib_artist (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  music_folder_id INT UNSIGNED NOT NULL,
  name            VARCHAR(500) NOT NULL,
  name_hash       BINARY(20) NOT NULL,             -- sha1(lowercased name)
  sort_name       VARCHAR(500) NOT NULL,
  slug            VARCHAR(255) NOT NULL,
  url_path        VARCHAR(600) NOT NULL,           -- 'lib/singles/some-artist'
  cover_id        INT UNSIGNED NULL,
  album_count     INT UNSIGNED NOT NULL DEFAULT 0,
  track_count     INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_lib_artist_name (music_folder_id, name_hash),
  UNIQUE KEY uq_lib_artist_slug (music_folder_id, slug),
  KEY ix_lib_artist_sort (music_folder_id, sort_name(100)),
  FULLTEXT KEY ft_lib_artist (name),
  FOREIGN KEY (music_folder_id) REFERENCES music_folder(id),
  FOREIGN KEY (cover_id) REFERENCES cover(id)
) ENGINE=InnoDB;

CREATE TABLE lib_album (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  music_folder_id INT UNSIGNED NOT NULL,
  lib_artist_id   INT UNSIGNED NOT NULL,
  name            VARCHAR(500) NOT NULL,
  name_hash       BINARY(20) NOT NULL,             -- sha1(lower(artist) \0 lower(album))
  sort_name       VARCHAR(500) NOT NULL,
  slug            VARCHAR(255) NOT NULL,
  url_path        VARCHAR(600) NOT NULL,           -- 'lib/singles/some-artist/some-album'
  url_hash        BINARY(20) NOT NULL,
  year            SMALLINT UNSIGNED NULL,
  genre           VARCHAR(100) NULL,
  cover_id        INT UNSIGNED NULL,
  song_count      INT UNSIGNED NOT NULL DEFAULT 0,
  duration_s      INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_lib_album_name (music_folder_id, name_hash),
  UNIQUE KEY uq_lib_album_slug (lib_artist_id, slug),
  UNIQUE KEY uq_lib_album_url (url_hash),
  KEY ix_lib_album_created (music_folder_id, created_at),
  FULLTEXT KEY ft_lib_album (name),
  FOREIGN KEY (music_folder_id) REFERENCES music_folder(id),
  FOREIGN KEY (lib_artist_id) REFERENCES lib_artist(id),
  FOREIGN KEY (cover_id) REFERENCES cover(id)
) ENGINE=InnoDB;

-- Users and security ------------------------------------------------------

CREATE TABLE user (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username             VARCHAR(64) NOT NULL UNIQUE,
  email                VARCHAR(255) NULL,
  password_hash        VARCHAR(255) NOT NULL,       -- argon2id
  totp_secret_enc      VARBINARY(255) NULL,         -- secretbox
  totp_pending_enc     VARBINARY(255) NULL,         -- a new authenticator's secret, until it is confirmed
  totp_enabled         TINYINT(1) NOT NULL DEFAULT 0,
  totp_last_step       BIGINT NULL,                 -- a code works once
  role                 ENUM('admin','user') NOT NULL DEFAULT 'user',
  can_download         TINYINT(1) NOT NULL DEFAULT 0,
  can_share            TINYINT(1) NOT NULL DEFAULT 0,
  can_playlist         TINYINT(1) NOT NULL DEFAULT 1,
  max_bitrate          INT UNSIGNED NOT NULL DEFAULT 0, -- 0 = unlimited
  daily_stream_cap_mb  INT UNSIGNED NOT NULL DEFAULT 20480,
  daily_download_cap_mb INT UNSIGNED NOT NULL DEFAULT 0,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  settings_json        JSON NULL,                   -- personal settings (sidebar index, columns, …)
  created_at           DATETIME NOT NULL,
  disabled_at          DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE user_folder (
  user_id         INT UNSIGNED NOT NULL,
  music_folder_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, music_folder_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (music_folder_id) REFERENCES music_folder(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE session (
  id_hash       BINARY(32) PRIMARY KEY,             -- sha256 of the cookie token
  user_id       INT UNSIGNED NOT NULL,
  created_at    DATETIME NOT NULL,
  last_seen_at  DATETIME NOT NULL,
  expires_at    DATETIME NOT NULL,                  -- sliding
  totp_at       DATETIME NULL,                      -- last TOTP check, for sensitive actions
  ip            VARCHAR(45) NOT NULL,
  user_agent    VARCHAR(255) NOT NULL,
  label         VARCHAR(100) NULL,
  csrf_token    CHAR(64) NOT NULL,
  revoked_at    DATETIME NULL,
  KEY ix_session_user (user_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- One-time codes that stand in for the authenticator app. Keyed hashes only.
CREATE TABLE recovery_code (
  user_id    INT UNSIGNED NOT NULL,
  code_hash  BINARY(32) NOT NULL,
  used_at    DATETIME NULL,
  PRIMARY KEY (user_id, code_hash),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE app_password (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  name         VARCHAR(100) NOT NULL,
  secret_enc   VARBINARY(255) NOT NULL,             -- secretbox; needed for Subsonic token auth
  scope        ENUM('stream','stream_download') NOT NULL DEFAULT 'stream',
  created_at   DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  last_used_ip VARCHAR(45) NULL,
  revoked_at   DATETIME NULL,
  KEY ix_app_password_user (user_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE api_key (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      INT UNSIGNED NOT NULL,
  name         VARCHAR(100) NOT NULL,
  key_hash     BINARY(32) NOT NULL UNIQUE,          -- sha256
  scope        ENUM('stream','stream_download') NOT NULL DEFAULT 'stream',
  created_at   DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  revoked_at   DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_failure (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username  VARCHAR(64) NOT NULL,
  ip        VARCHAR(45) NOT NULL,
  at        DATETIME NOT NULL,
  KEY ix_login_failure (username, ip, at),
  KEY ix_login_failure_ip (ip, at)
) ENGINE=InnoDB;

CREATE TABLE usage_day (
  user_id          INT UNSIGNED NOT NULL,
  day              DATE NOT NULL,
  bytes_streamed   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  bytes_downloaded BIGINT UNSIGNED NOT NULL DEFAULT 0,
  requests         INT UNSIGNED NOT NULL DEFAULT 0,
  cap_alerted_at    DATETIME NULL,                  -- one alert a day
  scrape_alerted_at DATETIME NULL,                  -- one alert an hour
  PRIMARY KEY (user_id, day),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- A track is charged once per user, day and kind, so a player's many range requests count as one.
CREATE TABLE usage_track_day (
  user_id    INT UNSIGNED NOT NULL,
  day        DATE NOT NULL,
  kind       ENUM('stream','download') NOT NULL,
  track_id   INT UNSIGNED NOT NULL,
  bytes      BIGINT UNSIGNED NOT NULL,
  charged_at DATETIME NULL,                         -- first charged: tracks per hour are counted from it
  PRIMARY KEY (user_id, day, kind, track_id),
  KEY ix_usage_track_recent (user_id, charged_at),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE audit (
  id      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  at      DATETIME NOT NULL,
  user_id INT UNSIGNED NULL,
  ip      VARCHAR(45) NULL,
  event   VARCHAR(50) NOT NULL,
  detail  JSON NULL,
  KEY ix_audit_at (at),
  KEY ix_audit_user (user_id, at)
) ENGINE=InnoDB;

-- Library interaction -------------------------------------------------------

CREATE TABLE playlist (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_id    INT UNSIGNED NOT NULL,
  name        VARCHAR(255) NOT NULL,
  comment     VARCHAR(1000) NULL,
  visibility  ENUM('private','shared') NOT NULL DEFAULT 'private',
  track_count INT UNSIGNED NOT NULL DEFAULT 0,
  duration_s  INT UNSIGNED NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  changed_at  DATETIME NOT NULL,
  KEY ix_playlist_owner (owner_id),
  KEY ix_playlist_visibility (visibility),
  FOREIGN KEY (owner_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE playlist_track (
  playlist_id INT UNSIGNED NOT NULL,
  position    INT UNSIGNED NOT NULL,
  track_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (playlist_id, position),
  KEY ix_playlist_track (track_id),
  FOREIGN KEY (playlist_id) REFERENCES playlist(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

-- Share links: a public, unguessable link to an album, folder or playlist that plays in a browser
-- without an account. Looked up by the token's SHA-256; the token itself is kept encrypted so that
-- its owner can copy the link again.
CREATE TABLE share (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token_hash      BINARY(32) NOT NULL UNIQUE,
  token_enc       VARBINARY(255) NOT NULL,
  owner_id        INT UNSIGNED NOT NULL,
  kind            ENUM('folder','lib_album','playlist') NOT NULL,
  ref_id          INT UNSIGNED NOT NULL,
  title           VARCHAR(500) NOT NULL,           -- what was shared, for the Shares list
  created_at      DATETIME NOT NULL,
  expires_at      DATETIME NULL,                   -- NULL = never
  revoked_at      DATETIME NULL,
  visits          INT UNSIGNED NOT NULL DEFAULT 0,
  last_visited_at DATETIME NULL,
  KEY ix_share_owner (owner_id, created_at),
  FOREIGN KEY (owner_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE star (
  user_id    INT UNSIGNED NOT NULL,
  kind       ENUM('folder','track','album','artist') NOT NULL,
  ref_id     INT UNSIGNED NOT NULL,
  starred_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, kind, ref_id),
  KEY ix_star_user_time (user_id, kind, starred_at),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE rating (
  user_id INT UNSIGNED NOT NULL,
  kind    ENUM('folder','track','album','artist') NOT NULL,
  ref_id  INT UNSIGNED NOT NULL,
  rating  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, kind, ref_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE play (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id   INT UNSIGNED NOT NULL,
  track_id  INT UNSIGNED NOT NULL,
  played_at DATETIME NOT NULL,
  client    VARCHAR(100) NULL,
  KEY ix_play_user_time (user_id, played_at),
  KEY ix_play_track (track_id),
  KEY ix_play_time (played_at),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

CREATE TABLE play_stat (
  user_id     INT UNSIGNED NOT NULL,
  track_id    INT UNSIGNED NOT NULL,
  play_count  INT UNSIGNED NOT NULL DEFAULT 0,
  last_played DATETIME NOT NULL,
  PRIMARY KEY (user_id, track_id),
  KEY ix_play_stat_count (user_id, play_count),
  KEY ix_play_stat_last (user_id, last_played),
  KEY ix_play_stat_track (track_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

CREATE TABLE now_playing (
  user_id    INT UNSIGNED NOT NULL,
  client     VARCHAR(100) NOT NULL,
  track_id   INT UNSIGNED NOT NULL,
  started_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, client),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

CREATE TABLE bookmark (
  user_id     INT UNSIGNED NOT NULL,
  track_id    INT UNSIGNED NOT NULL,
  position_ms BIGINT UNSIGNED NOT NULL,
  comment     VARCHAR(500) NULL,
  changed_at  DATETIME NOT NULL,
  PRIMARY KEY (user_id, track_id),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

CREATE TABLE play_queue (
  user_id          INT UNSIGNED PRIMARY KEY,
  current_track_id INT UNSIGNED NULL,
  position_ms      BIGINT UNSIGNED NOT NULL DEFAULT 0,
  changed_at       DATETIME NOT NULL,
  changed_by       VARCHAR(100) NULL,
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE play_queue_track (
  user_id  INT UNSIGNED NOT NULL,
  position INT UNSIGNED NOT NULL,
  track_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, position),
  FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id)
) ENGINE=InnoDB;

-- Scanner bookkeeping --------------------------------------------------------

CREATE TABLE scan_run (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  started_at     DATETIME NOT NULL,
  finished_at    DATETIME NULL,
  mode           ENUM('incremental','verify','dry_run') NOT NULL,
  outcome        ENUM('running','ok','aborted_preflight','aborted_missing','failed') NOT NULL DEFAULT 'running',
  preflight_json JSON NULL,                        -- per music folder: each check and its result
  health_issues  INT UNSIGNED NOT NULL DEFAULT 0,
  folders_seen   INT UNSIGNED NOT NULL DEFAULT 0,
  folders_changed INT UNSIGNED NOT NULL DEFAULT 0,
  tracks_added   INT UNSIGNED NOT NULL DEFAULT 0,
  tracks_changed INT UNSIGNED NOT NULL DEFAULT 0,
  tracks_missing INT UNSIGNED NOT NULL DEFAULT 0,
  covers_generated INT UNSIGNED NOT NULL DEFAULT 0,
  albums_without_art INT UNSIGNED NOT NULL DEFAULT 0,
  error          VARCHAR(1000) NULL
) ENGINE=InnoDB;

CREATE TABLE health_issue (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folder_id   INT UNSIGNED NOT NULL,
  track_id    INT UNSIGNED NULL,
  check_name  VARCHAR(40) NOT NULL,                -- artist_folder_vs_tag, year_folder_vs_tag, …
  path_value  VARCHAR(500) NULL,
  tag_value   VARCHAR(500) NULL,
  first_seen  DATETIME NOT NULL,
  last_seen   DATETIME NOT NULL,
  ignored     TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_health (folder_id, track_id, check_name),
  KEY ix_health_check (check_name, ignored),
  FOREIGN KEY (folder_id) REFERENCES folder(id) ON DELETE CASCADE,
  FOREIGN KEY (track_id) REFERENCES track(id) ON DELETE CASCADE
) ENGINE=InnoDB;

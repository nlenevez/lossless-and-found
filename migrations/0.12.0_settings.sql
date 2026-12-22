-- Server settings an admin changes in the browser (Settings > Server). config.php wins over these.
CREATE TABLE setting (
  name   VARCHAR(60) NOT NULL PRIMARY KEY,
  value  JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

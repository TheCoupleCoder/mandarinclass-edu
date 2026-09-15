<?php

class Database
{
	private string $host = 'localhost';
	private string $dbName = 'mandari1_portal';
	private string $username = 'mandari1_portaluser';
	private string $password = 'mandarinclasspassw0rd';

	public function __construct()
	{
		// Optional local override (gitignored). The E2E harness writes
		// config/database.local.php to point the app at a disposable test
		// database. Absent in normal operation → zero behaviour change.
		$override = __DIR__ . '/database.local.php';
		if (is_file($override)) {
			$cfg = require $override;
			if (is_array($cfg)) {
				$this->host     = $cfg['host']     ?? $this->host;
				$this->dbName   = $cfg['dbName']   ?? $this->dbName;
				$this->username = $cfg['username'] ?? $this->username;
				$this->password = $cfg['password'] ?? $this->password;
			}
		}
	}

	public function connect(): PDO
	{
		try {
			$dsn = "mysql:host={$this->host};dbname={$this->dbName};charset=utf8mb4";

			$pdo = new PDO($dsn, $this->username, $this->password);

			$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
			$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

			return $pdo;
		} catch (PDOException $e) {
			error_log('Database connection failed: ' . $e->getMessage());
			die('Database connection error.');
		}
	}
}
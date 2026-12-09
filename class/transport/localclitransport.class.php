<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file       fiscalprn/class/transport/localclitransport.class.php
 * \ingroup    fiscalprn
 * \brief      Isolated, locked local serial CLI transport wrapping IntTFHKA.exe (Windows) and tfinulx (Linux 64-bit).
 */

require_once __DIR__.'/fiscaltransport.interface.php';
require_once dirname(__DIR__).'/protocol/tfhkastatusparser.class.php';

/**
 * Local serial port transport using TFHKA CLI executable inside a locked per-terminal working directory.
 */
class LocalCliTransport implements FiscalTransportInterface
{
	/** @var string */
	private $serialPort;

	/** @var string */
	private $runtimeDir;

	/** @var string */
	private $binaryPath;

	/** @var bool */
	private $isWindows;

	/** @var string */
	private $lastError = '';

	/**
	 * Constructor.
	 *
	 * @param string      $serialPort Serial port name (e.g. 'COM99', 'COM3', '/dev/ttyUSB0')
	 * @param string      $runtimeDir Isolated writable directory for this terminal
	 * @param string|null $binaryPath Optional explicit executable path (defaults to module bin/)
	 */
	public function __construct(string $serialPort, string $runtimeDir, ?string $binaryPath = null)
	{
		$this->serialPort = trim($serialPort);
		$this->runtimeDir = rtrim(str_replace('\\', '/', $runtimeDir), '/');
		$this->isWindows = (DIRECTORY_SEPARATOR === '\\');

		if ($binaryPath !== null && $binaryPath !== '') {
			$this->binaryPath = $binaryPath;
		} else {
			$moduleRoot = dirname(__DIR__, 2);
			$this->binaryPath = $this->isWindows
				? $moduleRoot.'/bin/win/IntTFHKA.exe'
				: $moduleRoot.'/bin/linux64/tfinulx';
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function checkPrinter(): bool
	{
		$out = $this->runLocked(function (string $workDir) {
			$arg = $this->isWindows ? 'CheckFprinter()' : 'CheckFprinter';
			$this->execCli($workDir, array($arg));
			return $this->readLastLine($workDir.'/Retorno.txt');
		});

		$ok = (substr(strtoupper(trim((string) $out)), 0, 1) === 'T');
		if (!$ok && $this->lastError === '') {
			$this->lastError = 'Printer not detected on '.$this->serialPort.' (Retorno: '.$out.')';
		}
		return $ok;
	}

	/**
	 * {@inheritdoc}
	 */
	public function readFpStatus(): array
	{
		$raw = $this->runLocked(function (string $workDir) {
			if ($this->isWindows) {
				$this->execCli($workDir, array('ReadFpStatus()'));
				return $this->readLastLine($workDir.'/status_error.txt');
			}
			$this->execCli($workDir, array('ReadFpStatus', 'Status_Error.txt'));
			return $this->readLastLine($workDir.'/Status_Error.txt');
		});

		return TfhkaStatusParser::parseFpStatus((string) $raw);
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendCmd(string $cmd): bool
	{
		$batch = $this->sendBatch(array($cmd));
		return !empty($batch['ok']);
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendBatch(array $commands): array
	{
		if (empty($commands)) {
			return array('ok' => true, 'processed' => 0, 'failed_index' => null, 'error' => '');
		}

		$cleanLines = array();
		foreach ($commands as $cmd) {
			$cleanLines[] = rtrim((string) $cmd, "\r\n");
		}
		$expectedCount = count($cleanLines);

		$retorno = $this->runLocked(function (string $workDir) use ($cleanLines) {
			$batchFile = $workDir.'/batch_cmd.txt';
			file_put_contents($batchFile, implode("\n", $cleanLines));
			if ($this->isWindows) {
				$this->execCli($workDir, array('SendFileCmd(batch_cmd.txt'));
			} else {
				$this->execCli($workDir, array('SendFileCmd', 'batch_cmd.txt'));
			}
			return $this->readLastLine($workDir.'/Retorno.txt');
		});

		if ($retorno === null) {
			return array('ok' => false, 'processed' => 0, 'failed_index' => 0, 'error' => $this->lastError);
		}

		$trimmed = trim((string) $retorno);
		$processed = 0;
		if (preg_match('/(\d+)/', $trimmed, $m)) {
			$processed = (int) $m[1];
		} elseif (substr(strtoupper($trimmed), 0, 1) === 'T') {
			$processed = $expectedCount;
		}

		if ($processed < $expectedCount) {
			$this->lastError = 'Batch incomplete on '.$this->serialPort.': processed '.$processed.' of '.$expectedCount.' (Retorno: '.$trimmed.')';
			return array(
				'ok' => false,
				'processed' => $processed,
				'failed_index' => $processed,
				'error' => $this->lastError,
			);
		}

		return array(
			'ok' => true,
			'processed' => $processed,
			'failed_index' => null,
			'error' => '',
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function uploadStatus(string $code): array
	{
		$code = strtoupper(trim($code));
		$raw = $this->runLocked(function (string $workDir) use ($code) {
			$outFile = 'StatusData.txt';
			@unlink($workDir.'/'.$outFile);
			if ($this->isWindows) {
				$this->execCli($workDir, array('UploadStatusCmd('.$code, $outFile));
			} else {
				$this->execCli($workDir, array('UploadStatusCmd', $code, $outFile));
			}
			return $this->readLastLine($workDir.'/'.$outFile);
		});

		$str = (string) $raw;
		if ($str === '') {
			return array();
		}
		switch ($code) {
			case 'S1':
				return TfhkaStatusParser::parseS1($str);
			case 'S2':
				return TfhkaStatusParser::parseS2($str);
			case 'S3':
				return TfhkaStatusParser::parseS3($str);
			case 'S5':
				return TfhkaStatusParser::parseS5($str);
			default:
				return array('raw' => $str);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function uploadReport(string $code): array
	{
		$code = strtoupper(trim($code));
		$raw = $this->runLocked(function (string $workDir) use ($code) {
			$outFile = 'ReportData.txt';
			@unlink($workDir.'/'.$outFile);
			if ($this->isWindows) {
				$this->execCli($workDir, array('UploadReportCmd('.$code, $outFile));
			} else {
				$this->execCli($workDir, array('UploadReportCmd', $code, $outFile));
			}
			return file_exists($workDir.'/'.$outFile) ? (string) file_get_contents($workDir.'/'.$outFile) : '';
		});

		if ($raw === '') {
			return array();
		}
		return TfhkaStatusParser::parseReportXZ((string) $raw);
	}

	/**
	 * {@inheritdoc}
	 */
	public function getLastError(): string
	{
		return $this->lastError;
	}

	/**
	 * Acquire exclusive per-terminal lock, prepare Puerto.dat/Puerto.txt and working dir, and execute callback.
	 *
	 * @param callable $fn Callback receiving isolated $workDir
	 * @return mixed
	 */
	private function runLocked(callable $fn)
	{
		$this->lastError = '';
		if ($this->serialPort === '') {
			$this->lastError = 'Serial port is not configured';
			return null;
		}
		if (!file_exists($this->binaryPath)) {
			$this->lastError = 'TFHKA CLI binary not found: '.$this->binaryPath;
			return null;
		}
		if (!is_dir($this->runtimeDir) && !@mkdir($this->runtimeDir, 0775, true)) {
			$this->lastError = 'Cannot create runtime directory: '.$this->runtimeDir;
			return null;
		}

		$lockHandle = @fopen($this->runtimeDir.'/.lock', 'c');
		if ($lockHandle === false) {
			$this->lastError = 'Cannot open lock file in '.$this->runtimeDir;
			return null;
		}
		if (!@flock($lockHandle, LOCK_EX)) {
			fclose($lockHandle);
			$this->lastError = 'Could not acquire printer lock';
			return null;
		}

		try {
			$portFile = $this->isWindows ? $this->runtimeDir.'/Puerto.dat' : $this->runtimeDir.'/Puerto.txt';
			file_put_contents($portFile, $this->serialPort);

			// Clean stale return files prior to execution
			@unlink($this->runtimeDir.'/Retorno.txt');
			@unlink($this->runtimeDir.'/status_error.txt');
			@unlink($this->runtimeDir.'/Status_Error.txt');

			return $fn($this->runtimeDir);
		} finally {
			@flock($lockHandle, LOCK_UN);
			@fclose($lockHandle);
		}
	}

	/**
	 * Execute the TFHKA CLI binary inside $workDir using proc_open (prevents cwd leaks across requests).
	 *
	 * @param string   $workDir Isolated working directory
	 * @param string[] $args    CLI arguments
	 * @return void
	 */
	private function execCli(string $workDir, array $args): void
	{
		$escapedArgs = array();
		foreach ($args as $a) {
			$escapedArgs[] = escapeshellarg($a);
		}
		$cmd = escapeshellarg($this->binaryPath).' '.implode(' ', $escapedArgs);

		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);
		$proc = @proc_open($cmd, $descriptors, $pipes, $workDir);
		if (!is_resource($proc)) {
			$this->lastError = 'Failed to spawn TFHKA CLI process';
			return;
		}
		@fclose($pipes[0]);
		$stdout = @stream_get_contents($pipes[1]);
		$stderr = @stream_get_contents($pipes[2]);
		@fclose($pipes[1]);
		@fclose($pipes[2]);
		$exitCode = proc_close($proc);
		if ($exitCode !== 0 && trim((string) $stderr) !== '') {
			$this->lastError = trim((string) $stderr);
		} elseif ($exitCode !== 0 && $this->lastError === '' && !file_exists($workDir.'/Retorno.txt')) {
			$this->lastError = 'TFHKA CLI exited with code '.$exitCode.': '.trim((string) $stdout);
		}
	}

	/**
	 * Read the last non-empty line from a TFHKA output file.
	 */
	private function readLastLine(string $path): ?string
	{
		if (!file_exists($path)) {
			return null;
		}
		$lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if (!is_array($lines) || empty($lines)) {
			return null;
		}
		return (string) end($lines);
	}
}

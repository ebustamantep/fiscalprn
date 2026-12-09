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
 * \file       fiscalprn/class/transport/tcpsockettransport.class.php
 * \ingroup    fiscalprn
 * \brief      Pure-PHP stream socket client for TFHKA TCP/IP printer bridge (AgenteFiscalHKA / DemoTCPIP-PHP).
 */

require_once __DIR__.'/fiscaltransport.interface.php';
require_once dirname(__DIR__).'/protocol/tfhkastatusparser.class.php';

/**
 * TCP/IP socket client communicating with the POS bridge using null-terminated "Cmd():Payload\0" packets.
 */
class TcpSocketTransport implements FiscalTransportInterface
{
	/** @var string */
	private $host;

	/** @var int */
	private $port;

	/** @var int */
	private $timeoutSec;

	/** @var int */
	private $reportTimeoutSec;

	/** @var resource|null */
	private $stream = null;

	/** @var bool */
	private $ownsStream = true;

	/** @var string */
	private $readBuffer = '';

	/** @var string */
	private $lastError = '';

	/**
	 * Constructor.
	 *
	 * @param string $host             Target IP or hostname
	 * @param int    $port             Target TCP port
	 * @param int    $timeoutSec       Timeout in seconds for normal commands
	 * @param int    $reportTimeoutSec Timeout in seconds for Z/X reports
	 */
	public function __construct(string $host, int $port, int $timeoutSec = 5, int $reportTimeoutSec = 30)
	{
		$this->host = trim($host);
		$this->port = $port;
		$this->timeoutSec = max(1, $timeoutSec);
		$this->reportTimeoutSec = max(5, $reportTimeoutSec);
	}

	/**
	 * Destructor ensures owned socket stream is closed cleanly.
	 */
	public function __destruct()
	{
		if ($this->ownsStream && is_resource($this->stream)) {
			@fclose($this->stream);
		}
		$this->stream = null;
	}

	/**
	 * Create instance bound to an already-open stream resource (useful for tests).
	 *
	 * @param resource $stream           Connected stream resource
	 * @param int      $timeoutSec       Timeout in seconds
	 * @param int      $reportTimeoutSec Report timeout in seconds
	 * @return self
	 */
	public static function fromExistingStream($stream, int $timeoutSec = 5, int $reportTimeoutSec = 30): self
	{
		$obj = new self('stream', 0, $timeoutSec, $reportTimeoutSec);
		$obj->stream = $stream;
		$obj->ownsStream = false;
		return $obj;
	}

	/**
	 * {@inheritdoc}
	 */
	public function checkPrinter(): bool
	{
		$payload = $this->exchangePacket('CheckFprinter():1', $this->timeoutSec);
		if ($payload === null) {
			return false;
		}
		return (strcasecmp(trim($payload), 'True') === 0 || substr(strtoupper(trim($payload)), 0, 1) === 'T');
	}

	/**
	 * {@inheritdoc}
	 */
	public function readFpStatus(): array
	{
		$payload = $this->exchangePacket('ReadFpStatus():1', $this->timeoutSec);
		if ($payload === null) {
			return TfhkaStatusParser::parseFpStatus('0 128');
		}
		return TfhkaStatusParser::parseFpStatus($payload);
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendCmd(string $cmd): bool
	{
		$cleanCmd = rtrim($cmd, "\r\n");
		$isZ = ($cleanCmd === 'I0Z');
		$payload = $this->exchangePacket('SendCmd():'.$cleanCmd, $isZ ? $this->reportTimeoutSec : $this->timeoutSec);
		if ($payload === null) {
			return false;
		}
		$ok = (strcasecmp(trim($payload), 'True') === 0 || substr(strtoupper(trim($payload)), 0, 1) === 'T');
		if (!$ok && $this->lastError === '') {
			$this->lastError = 'Printer rejected command: '.$cleanCmd.' (response: '.$payload.')';
		}
		return $ok;
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendBatch(array $commands): array
	{
		$processed = 0;
		foreach ($commands as $idx => $cmd) {
			if (!$this->sendCmd((string) $cmd)) {
				return array(
					'ok' => false,
					'processed' => $processed,
					'failed_index' => (int) $idx,
					'error' => $this->lastError,
				);
			}
			$processed++;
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
		$payload = $this->exchangePacket('UploadStatus():'.$code, $this->timeoutSec);
		if ($payload === null || $payload === 'Error') {
			return array();
		}
		$fields = explode('|', $payload);
		switch ($code) {
			case 'S1':
				return TfhkaStatusParser::parseS1($fields);
			case 'S2':
				return TfhkaStatusParser::parseS2($fields);
			case 'S3':
				return TfhkaStatusParser::parseS3($fields);
			case 'S5':
				return TfhkaStatusParser::parseS5($fields);
			default:
				return array('raw' => $fields);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function uploadReport(string $code): array
	{
		$code = strtoupper(trim($code));
		$payload = $this->exchangePacket('UploadReport():'.$code, $this->reportTimeoutSec);
		if ($payload === null || $payload === 'Error') {
			return array();
		}
		return TfhkaStatusParser::parseReportXZ(explode('|', $payload));
	}

	/**
	 * {@inheritdoc}
	 */
	public function getLastError(): string
	{
		return $this->lastError;
	}

	/**
	 * Ensure TCP socket stream is connected.
	 */
	private function ensureConnected(): bool
	{
		if (is_resource($this->stream) && !feof($this->stream)) {
			return true;
		}
		if (!$this->ownsStream) {
			$this->lastError = 'Injected stream is closed';
			return false;
		}
		if ($this->host === '' || $this->port <= 0) {
			$this->lastError = 'Invalid TCP host or port';
			return false;
		}

		$errno = 0;
		$errstr = '';
		$remote = 'tcp://'.$this->host.':'.$this->port;
		$stream = @stream_socket_client($remote, $errno, $errstr, $this->timeoutSec);
		if ($stream === false) {
			$this->lastError = 'TCP connection failed to '.$remote.': '.$errstr.' ('.$errno.')';
			return false;
		}
		$this->stream = $stream;
		$this->readBuffer = '';
		return true;
	}

	/**
	 * Send a null-terminated packet and read response until '\0', stripping "Resultado:" prefix.
	 */
	private function exchangePacket(string $packet, int $timeoutSec): ?string
	{
		$this->lastError = '';
		if (!$this->ensureConnected()) {
			return null;
		}

		stream_set_timeout($this->stream, $timeoutSec);
		$wire = $packet."\0";
		$totalLen = strlen($wire);
		$written = 0;
		while ($written < $totalLen) {
			$n = @fwrite($this->stream, substr($wire, $written));
			if ($n === false || $n === 0) {
				$this->lastError = 'Failed writing packet to TCP fiscal bridge';
				return null;
			}
			$written += $n;
		}
		@fflush($this->stream);

		$deadline = microtime(true) + $timeoutSec;
		while (true) {
			$nulPos = strpos($this->readBuffer, "\0");
			if ($nulPos !== false) {
				$rawMsg = substr($this->readBuffer, 0, $nulPos);
				$this->readBuffer = substr($this->readBuffer, $nulPos + 1);
				// Standard response packet format is "Resultado:<payload>"
				$colonPos = strpos($rawMsg, ':');
				if ($colonPos !== false) {
					return substr($rawMsg, $colonPos + 1);
				}
				return $rawMsg;
			}

			if (microtime(true) > $deadline) {
				$this->lastError = 'Timeout waiting response from TCP fiscal bridge';
				return null;
			}

			$chunk = @fread($this->stream, 4096);
			$meta = stream_get_meta_data($this->stream);
			if (!empty($meta['timed_out'])) {
				$this->lastError = 'Socket read timeout from TCP fiscal bridge';
				return null;
			}
			if ($chunk === false || ($chunk === '' && feof($this->stream))) {
				$this->lastError = 'TCP fiscal bridge closed the connection unexpectedly';
				return null;
			}
			$this->readBuffer .= $chunk;
		}
	}
}

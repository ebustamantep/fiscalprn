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
 * \file       fiscalprn/class/transport/fiscaltransport.interface.php
 * \ingroup    fiscalprn
 * \brief      Transport abstraction for TFHKA fiscal printers (Local CLI, Remote TCP Socket, Mock).
 */

/**
 * Common interface for TFHKA fiscal printer transports.
 */
interface FiscalTransportInterface
{
	/**
	 * Verify printer connection and port availability.
	 *
	 * @return bool
	 */
	public function checkPrinter(): bool;

	/**
	 * Read status and error codes from printer.
	 *
	 * @return array<string,mixed> Parsed status array from TfhkaStatusParser::parseFpStatus
	 */
	public function readFpStatus(): array;

	/**
	 * Send a single ASCII command frame.
	 *
	 * @param string $cmd TFHKA ASCII command payload
	 * @return bool
	 */
	public function sendCmd(string $cmd): bool;

	/**
	 * Send a batch of commands atomically (aborts on first failure).
	 *
	 * @param string[] $commands Ordered list of TFHKA ASCII commands
	 * @return array<string,mixed> ['ok' => bool, 'processed' => int, 'failed_index' => ?int, 'error' => string]
	 */
	public function sendBatch(array $commands): array;

	/**
	 * Upload status structure (S1, S2, S3, S5).
	 *
	 * @param string $code Status code (S1..S5)
	 * @return array<string,mixed>
	 */
	public function uploadStatus(string $code): array;

	/**
	 * Upload X or Z report totals (U0X, U0Z).
	 *
	 * @param string $code Report code (U0X or U0Z)
	 * @return array<string,mixed>
	 */
	public function uploadReport(string $code): array;

	/**
	 * Return last human-readable transport error.
	 *
	 * @return string
	 */
	public function getLastError(): string;
}

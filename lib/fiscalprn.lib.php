<?php
/* Copyright (C) 2026		SuperAdmin
 * Copyright (C) 2025       Frédéric France         <frederic.france@free.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    fiscalprn/lib/fiscalprn.lib.php
 * \ingroup fiscalprn
 * \brief   Library files with common functions for FiscalPrn
 */

/**
 * Prepare admin pages header
 *
 * @return array<array{string,string,string}>
 */
function fiscalprnAdminPrepareHead()
{
	global $langs, $conf;

	// global $db;
	// $extrafields = new ExtraFields($db);
	// $extrafields->fetch_name_optionals_label('myobject');

	$langs->load("fiscalprn@fiscalprn");

	$h = 0;
	$head = array();

	$head[$h][0] = dolBuildUrl(dol_buildpath("/fiscalprn/admin/setup.php", 1));
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dolBuildUrl(dol_buildpath("/fiscalprn/admin/terminals.php", 1));
	$head[$h][1] = $langs->trans("FiscalPrnTerminals");
	$head[$h][2] = 'terminals';
	$h++;

	$head[$h][0] = dolBuildUrl(dol_buildpath("/fiscalprn/admin/about.php", 1));
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@fiscalprn:/fiscalprn/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@fiscalprn:/fiscalprn/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'fiscalprn@fiscalprn');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'fiscalprn@fiscalprn', 'remove');

	return $head;
}

/**
 * Build a ready-to-run Windows POS bridge agent .zip tailored for a fiscal terminal.
 *
 * @param object $terminal   Terminal object (code, serial_port, tcp_port, etc.)
 * @param string $distDir    Path to client-agent/dist directory
 * @param string $outZipPath Destination zip path
 * @return array{ok:bool,path:string,error:string}
 */
function fiscalprnBuildAgentZip($terminal, string $distDir, string $outZipPath): array
{
	if (!class_exists('ZipArchive')) {
		return array('ok' => false, 'path' => '', 'error' => 'PHP ZipArchive extension is not enabled.');
	}

	$requiredFiles = array(
		'AgenteFiscalHKA.exe',
		'AgenteFiscalHKA.exe.config',
		'TfhkaNet.dll',
		'README-CAJA.txt',
	);
	foreach ($requiredFiles as $fileName) {
		if (!file_exists($distDir.'/'.$fileName)) {
			return array('ok' => false, 'path' => '', 'error' => 'Missing agent artifact: '.$fileName);
		}
	}

	$comPort = !empty($terminal->serial_port) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $terminal->serial_port) : 'AUTO';
	$tcpPort = !empty($terminal->tcp_port) ? (int) $terminal->tcp_port : 8090;
	if ($tcpPort <= 0 || $tcpPort > 65535) {
		$tcpPort = 8090;
	}

	$customIni = "# AgenteFiscalHKA - Configuracion pregenerada para terminal ".(!empty($terminal->code) ? $terminal->code : 'POS')."\r\n"
		."ComPort=".$comPort."\r\n"
		."TcpBind=0.0.0.0\r\n"
		."TcpPort=".$tcpPort."\r\n"
		."AutoStart=1\r\n"
		."DryRun=0\r\n"
		."LogFile=agente_fiscal.log\r\n";

	$zip = new ZipArchive();
	if ($zip->open($outZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
		return array('ok' => false, 'path' => '', 'error' => 'Cannot create zip file: '.$outZipPath);
	}

	foreach ($requiredFiles as $fileName) {
		$zip->addFile($distDir.'/'.$fileName, $fileName);
	}
	$zip->addFromString('settings.ini', $customIni);
	$zip->close();

	return array('ok' => true, 'path' => $outZipPath, 'error' => '');
}

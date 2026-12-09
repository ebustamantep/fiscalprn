<?php
/* Copyright (C) 2004-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2026		SuperAdmin
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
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
 * \file    fiscalprn/admin/about.php
 * \ingroup fiscalprn
 * \brief   About page of module FiscalPrn.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
require_once '../lib/fiscalprn.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array("errors", "admin", "fiscalprn@fiscalprn"));

// Access control
if (!$user->admin && !$user->hasRight('fiscalprn', 'admin')) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');


/*
 * Actions
 */

// None


/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title = "FiscalPrnSetup";

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-fiscalprn page-admin_about');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.img_picto($langs->trans("BackToModuleList"), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = fiscalprnAdminPrepareHead();
print dol_get_fiche_head($head, 'about', $langs->trans($title), 0, 'fiscalprn@fiscalprn');

dol_include_once('/fiscalprn/core/modules/modFiscalPrn.class.php');
$tmpmodule = new modFiscalPrn($db);
print '<div class="opacitymedium" style="margin-bottom:14px;">'.$tmpmodule->getDescLong().'</div>';

// Build dynamic links to companion pages
$urlSetup = dol_buildpath('/custom/fiscalprn/admin/setup.php', 1);
$urlTerminals = dol_buildpath('/custom/fiscalprn/admin/terminals.php', 1);
$urlConsole = dol_buildpath('/custom/fiscalprn/fiscalprnindex.php', 1);

?>
<style>
.fiscal-manual {
	max-width: 1120px;
	line-height: 1.55;
}
.fiscal-manual-toc {
	background: #f8f9fa;
	border: 1px solid #d0d7de;
	border-radius: 6px;
	padding: 12px 18px;
	margin-bottom: 18px;
}
.fiscal-manual-toc ul {
	margin: 6px 0 0 18px;
	columns: 2;
}
.fiscal-manual-card {
	background: #ffffff;
	border: 1px solid #e1e4e8;
	border-radius: 6px;
	padding: 16px 20px;
	margin-bottom: 16px;
}
.fiscal-manual-card h3 {
	margin-top: 0;
	border-bottom: 1px solid #eaecef;
	padding-bottom: 6px;
	color: #1f4e78;
}
.fiscal-manual-card code {
	background: #f3f4f6;
	padding: 1px 5px;
	border-radius: 3px;
}
.fiscal-manual-note {
	background: #eef6ff;
	border-left: 4px solid #0d6efd;
	padding: 10px 14px;
	margin: 10px 0;
}
.fiscal-manual-warn {
	background: #fff8e6;
	border-left: 4px solid #d97706;
	padding: 10px 14px;
	margin: 10px 0;
}
</style>

<div class="fiscal-manual">
	<div class="fiscal-manual-toc">
		<strong>Manual de Usuario - Impresora Fiscal TFHKA (Venezuela / SENIAT)</strong>
		<ul>
			<li><a href="#sec-correlativo">1. Correlativo fiscal ya en uso (impresora usada)</a></li>
			<li><a href="#sec-arquitectura">2. Arquitectura Local vs. Remota TCP/IP</a></li>
			<li><a href="#sec-produccion-pc">3. Instalación en la PC de Caja (Producción)</a></li>
			<li><a href="#sec-config-dolibarr">4. Configuración en Dolibarr (Parámetros y Terminales)</a></li>
			<li><a href="#sec-operacion-diaria">5. Operación Diaria: TakePOS, Facturación e IGTF 3%</a></li>
			<li><a href="#sec-consola-xz">6. Consola Fiscal: Estado, Gaveta, Reporte X y Cierre Z</a></li>
			<li><a href="#sec-soporte">7. Diagnóstico y Solución de Problemas</a></li>
		</ul>
	</div>

	<div id="sec-correlativo" class="fiscal-manual-card">
		<h3>1. ¿Qué pasa si la impresora fiscal ya tiene un correlativo en uso?</h3>
		<p>Por normativa fiscal (SENIAT), toda máquina fiscal The Factory HKA (SRP-350, HKA80, SRP-812, DT-230, PP9-Plus, HKA112) guarda su contador secuencial de Facturas, Notas de Crédito y Reportes Z dentro de su <strong>Memoria Fiscal inviolable</strong>. <strong>No es posible ni necesario configurar o reiniciar el correlativo manualmente en Dolibarr para continuar facturando.</strong></p>
		<ul>
			<li><strong>Continuidad automática:</strong> si la impresora va actualmente por la factura fiscal <code>00001452</code>, al emitir la primera factura desde Dolibarr la máquina imprimirá automáticamente la <code>00001453</code>.</li>
			<li><strong>Lectura y registro en Dolibarr:</strong> inmediatamente después de cerrar el comprobante, el módulo ejecuta una consulta de estado <code>S1</code> a la impresora, captura el número fiscal real asignado y lo guarda en el historial fiscal (<code>llx_fiscalprn_document</code>) y en el campo extra <em>N° Documento Fiscal</em> de la factura.</li>
			<li><strong>Independencia con la referencia Dolibarr:</strong> la numeración interna administrativa de Dolibarr (ej. <code>FA2612-0001</code>) puede iniciar en 1 aunque la impresora vaya en <code>00001453</code>; ambos códigos quedan vinculados en la ficha de la factura.</li>
		</ul>
		<div class="fiscal-manual-warn">
			<strong>Excepción - Notas de Crédito sobre facturas impresas ANTES de instalar Dolibarr:</strong><br>
			Si necesitas anular con una Nota de Crédito una factura emitida previamente fuera de Dolibarr, el sistema te solicitará por pantalla los 3 datos fiscales obligatorios exigidos por SENIAT (comandos <code>iF*</code>, <code>iD*</code>, <code>iI*</code>):
			<strong>N° Factura Fiscal afectada (8 dígitos)</strong>, <strong>Fecha de emisión original (DD/MM/YYYY)</strong> y <strong>Serial de la máquina fiscal</strong>. Para facturas emitidas desde este módulo, dichos datos se autocompletan solos.
		</div>
	</div>

	<div id="sec-arquitectura" class="fiscal-manual-card">
		<h3>2. Arquitectura y Modos de Transporte Soportados</h3>
		<table class="noborder centpercent">
			<tr class="liste_titre">
				<th>Modo</th>
				<th>Cuándo usarlo</th>
				<th>Componentes que intervienen</th>
			</tr>
			<tr class="oddeven">
				<td><strong>Remoto TCP/IP</strong><br>(Recomendado para multi-caja o servidor en nube)</td>
				<td>Dolibarr corre en un servidor Linux/Windows o en la nube (con VPN/LAN) y cada impresora está conectada por USB/Serial a la PC de cada caja.</td>
				<td>Dolibarr (<code>TcpSocketTransport</code>) &rarr; Puerto TCP <code>8090</code> &rarr; <code>AgenteFiscalHKA.exe</code> en la PC Caja &rarr; Puerto <code>COMx</code>.</td>
			</tr>
			<tr class="oddeven">
				<td><strong>Local Serial CLI</strong></td>
				<td>Dolibarr y la impresora fiscal están conectados físicamente en el mismo computador.</td>
				<td>Dolibarr (<code>LocalCliTransport</code>) &rarr; binario local <code>IntTFHKA.exe</code> (Windows) o <code>tfinulx</code> (Linux 64-bit) &rarr; Puerto <code>COMx</code> / <code>/dev/ttyUSB0</code>.</td>
			</tr>
			<tr class="oddeven">
				<td><strong>Simulador Mock</strong></td>
				<td>Capacitación de cajeros y pruebas sin impresora física conectada.</td>
				<td><code>MockTransport</code> integrado en memoria (genera respuestas simuladas <code>S1..S5</code>, IGTF y Reportes X/Z).</td>
			</tr>
		</table>
	</div>

	<div id="sec-produccion-pc" class="fiscal-manual-card">
		<h3>3. Qué instalar en la PC de Caja en Producción (Windows 10 / 11)</h3>
		<p>En la estación donde se encuentra conectada físicamente la impresora TFHKA por USB o RS-232 <strong>no necesita PHP, Laragon ni permisos de Administrador</strong> para operar diariamente:</p>
		<ol>
			<li><strong>Driver USB-Serial de la impresora:</strong> instale el controlador correspondiente al cable/modelo (Prolific, FTDI, CH340 o CDC) y verifique en el <em>Administrador de dispositivos &rarr; Puertos (COM y LPT)</em> qué puerto quedó asignado (ej. <code>COM3</code>).</li>
			<li><strong>Microsoft .NET Framework 4.8:</strong> ya viene incluido de fábrica en Windows 10 y Windows 11.</li>
			<li><strong>Descargar el Agente Puente desde Dolibarr:</strong> ingrese a <a href="<?php echo dol_escape_htmltag($urlTerminals); ?>">Configuración &rarr; Terminales Fiscales</a> y pulse <strong>Descargar Agente Windows POS (.zip)</strong> en la fila de la terminal deseada.</li>
			<li><strong>Descomprimir e iniciar:</strong> extraiga el contenido en una carpeta fija (ej. <code>C:\FiscalPrnAgent\</code>) manteniendo juntos:
				<code>AgenteFiscalHKA.exe</code>, <code>AgenteFiscalHKA.exe.config</code>, <code>TfhkaNet.dll</code> y <code>settings.ini</code> (ya preconfigurado con el puerto COM y TCP de esa terminal).</li>
			<li><strong>Ejecutar sin UAC:</strong> haga doble clic en <code>AgenteFiscalHKA.exe</code>. Aparecerá un icono silencioso en la bandeja del reloj sin ventanas bloqueantes. Para arranque automático al encender Windows, presione <code>Win + R</code>, escriba <code>shell:startup</code> y coloque allí un acceso directo a <code>AgenteFiscalHKA.exe</code>.</li>
			<li><strong>Firewall de Windows (solo si Dolibarr está en otro equipo):</strong> permita conexiones TCP entrantes al puerto configurado en <code>TcpPort</code> (por defecto <code>8090</code>) desde la IP del servidor Dolibarr o VPN.</li>
		</ol>
	</div>

	<div id="sec-config-dolibarr" class="fiscal-manual-card">
		<h3>4. Configuración en Dolibarr</h3>
		<h4>A. Parámetros Generales (<a href="<?php echo dol_escape_htmltag($urlSetup); ?>">Ir a Configuración</a>)</h4>
		<ul>
			<li><strong>Código de Moneda Bolívar:</strong> ingrese el código configurado en el módulo Multimoneda que recibe la tasa BCV (por defecto <code>VEF</code>, compatible también con <code>VES</code> o <code>VED</code>).</li>
			<li><strong>Tasa de Respaldo:</strong> valor de emergencia utilizado únicamente si la factura fue creada en USD y no existe tasa vigente en Multimoneda.</li>
			<li><strong>Imprimir Referencia USD y Tasa BCV (i01):</strong> añade en el ticket fiscal una línea informativa con el monto referencial en divisas y la tasa aplicada.</li>
			<li><strong>Imprimir Código de Barras por Ítem:</strong> envía el comando <code>Y</code> cuando el producto posee código EAN-13 válido.</li>
		</ul>

		<h4>B. Terminales Fiscales (<a href="<?php echo dol_escape_htmltag($urlTerminals); ?>">Ir a Terminales</a>)</h4>
		<ul>
			<li><strong>N° Terminal TakePOS asociado:</strong> asocia la impresora a una caja específica de TakePOS (ej. <code>1</code>, <code>2</code>), o déjelo vacío para usarla como terminal general.</li>
			<li><strong>Modelo TFHKA y Flag 21:</strong> seleccione el modelo exacto para respetar sus límites de caracteres por descripción y decimales (<code>00</code> estándar de 8 enteros + 2 decimales, o <code>30</code> extendido en Familia A como HKA80 / SRP-812).</li>
			<li><strong>Habilitar IGTF 3% Divisas (Flag 50=01 + CMD 199):</strong> active esta casilla si su comercio percibe pagos en divisas (efectivo USD/EUR, Zelle, etc.) sujetos al 3% de IGTF.</li>
			<li><strong>Serial Fiscal Esperado (opcional):</strong> si se rellena, el módulo valida que el serial reportado por <code>S1</code> coincida con la máquina configurada antes de cerrar operaciones.</li>
			<li><strong>Mapeo JSON Medios de Pago (opcional):</strong> sobrescribe el slot TFHKA (<code>01..24</code>) según <code>CODIGO_MONEDA</code> (ejemplo: <code>{"LIQBS_VES":1,"CB_VES":13,"VIR_VES":14,"LIQ_FX":20}</code>).</li>
			<li>Use el botón <strong>Probar Conexión (S1 / S3 / S5)</strong> para confirmar comunicación, RIF, tasas programadas (0% y 16%), serial y memoria de auditoría disponible.</li>
		</ul>

		<h4>C. Permisos de Usuarios</h4>
		<p>En <em>Inicio &rarr; Usuarios &amp; Grupos &rarr; Permisos</em> active para sus cajeros y supervisores según corresponda:
			<code>Consultar estado</code>, <code>Emitir facturas, notas de crédito y abrir gaveta</code>, <code>Emitir Reportes X y Z</code> y <code>Configurar terminales</code>.</p>
	</div>

	<div id="sec-operacion-diaria" class="fiscal-manual-card">
		<h3>5. Operación Diaria: TakePOS, Backoffice e IGTF 3%</h3>
		<ol>
			<li><strong>Cierre y cobro normal:</strong> facture y registre los pagos en TakePOS o en Facturación (en Bolívares, en USD o combinados entre cuenta <code>CASH-POS</code> en USD y <code>CAJAVEF</code> en Bolívares). El sistema <strong>no imprime automáticamente</strong> al cobrar, evitando atascos o documentos erróneos si hay un problema de papel o conexión.</li>
			<li><strong>Botón explícito "Imprimir Fiscal":</strong>
				<ul>
					<li>En <strong>TakePOS</strong>: pulse el botón <strong>Imprimir Fiscal</strong> ubicado sobre el ticket abierto o en la barra superior.</li>
					<li>En <strong>Ficha de Factura (Backoffice)</strong>: sobre cualquier factura o nota de crédito validada/pagada, pulse el botón de acción <strong>Imprimir Fiscal</strong>.</li>
				</ul>
			</li>
			<li><strong>Conversión automática USD &rarr; Bolívares e IGTF 3%:</strong>
				<ul>
					<li>Todos los montos enviados a la máquina fiscal se convierten automáticamente a Bolívares usando la tasa de la factura o la tasa BCV vigente del día en Multimoneda.</li>
					<li>Si existe un cobro en moneda extranjera (divisa distinta al Bolívar), el monto en Bolívares va a los slots <code>01..19</code> y la porción en divisa al slot <code>20..24</code> (por defecto <code>20</code>). La impresora calcula el <strong>3% de IGTF</strong> exclusivamente sobre la porción en divisa y el módulo cierra obligatoriamente la factura con <code>CMD 199</code>.</li>
					<li>Si existe un desfase de <code>0.01 Bs.</code> por redondeo línea a línea frente a la suma en USD, el módulo consulta <code>S2</code> tras cargar los ítems y ajusta automáticamente el último pago para cuadrar exacto.</li>
				</ul>
			</li>
			<li><strong>Reimpresión de copia:</strong> una vez fiscalizada, el botón cambia automáticamente a <strong>Copia Fiscal #XXXXXXXX</strong> (comando <code>RU</code>) y se bloquea cualquier intento accidental de reemisión como factura nueva.</li>
		</ol>
	</div>

	<div id="sec-consola-xz" class="fiscal-manual-card">
		<h3>6. Consola Fiscal: Estado en Vivo, Gaveta, Reporte X y Cierre Z</h3>
		<p>Acceda desde el menú superior <strong>Consola Fiscal TFHKA</strong> o directamente en TakePOS mediante el botón <strong>Caja Fiscal X/Z</strong> (<a href="<?php echo dol_escape_htmltag($urlConsole); ?>">Abrir Consola</a>):</p>
		<ul>
			<li><strong>Probar Conexión (S1 / S3 / S5):</strong> muestra serial de máquina, RIF programado, última factura, última nota de crédito, último Z, estado del Flag 50 (IGTF) y capacidad libre de memoria de auditoría.</li>
			<li><strong>Emitir Reporte X:</strong> imprime el resumen parcial de ventas del turno actual <strong>sin cerrar</strong> los acumuladores fiscales.</li>
			<li><strong>Emitir Cierre Diario (Reporte Z):</strong> imprime el cierre fiscal oficial del día (solicita confirmación previa), reinicia los acumuladores diarios de la impresora y guarda un registro histórico (<code>N° Z</code>, fecha, ventas totales e IGTF) visible en la tabla derecha de la Consola.</li>
			<li><strong>Abrir Gaveta:</strong> envía el pulso de apertura de cajón portamonedas conectado a la impresora.</li>
			<li><strong>Anular Transacción Abierta (CMD 7):</strong> cancela un documento fiscal que haya quedado abierto a medias en la impresora (por ejemplo tras un corte eléctrico o falta de papel antes del cierre).</li>
		</ul>
	</div>

	<div id="sec-soporte" class="fiscal-manual-card">
		<h3>7. Diagnóstico y Solución de Problemas Frecuentes</h3>
		<table class="noborder centpercent">
			<tr class="liste_titre">
				<th>Síntoma / Mensaje</th>
				<th>Causa probable</th>
				<th>Acción recomendada</th>
			</tr>
			<tr class="oddeven">
				<td>Error de conexión TCP al pulsar <em>Imprimir Fiscal</em></td>
				<td>El <code>AgenteFiscalHKA.exe</code> no está abierto en la PC de caja o el firewall bloquea el puerto <code>8090</code>.</td>
				<td>Verifique el icono en la bandeja de Windows en la caja, revise <code>agente_fiscal.log</code> junto al ejecutable y confirme la regla de entrada en el firewall.</td>
			</tr>
			<tr class="oddeven">
				<td>Error de comunicación con impresora (código <code>128</code> o <code>137</code>)</td>
				<td>Impresora apagada, cable USB desconectado o el puerto <code>COMx</code> cambió en Windows.</td>
				<td>En el icono de bandeja del agente pulse clic derecho &rarr; <em>Reconectar Puerto COM</em>, o ajuste <code>ComPort=AUTO</code> en <code>settings.ini</code>.</td>
			</tr>
			<tr class="oddeven">
				<td>No calcula IGTF 3% al cobrar en USD</td>
				<td>El <code>Flag 50</code> de la impresora no está en <code>01</code> o el cobro se registró en una cuenta bancaria en Bolívares.</td>
				<td>Ejecute <em>Probar Conexión</em> para verificar <code>Flag 50 = 01</code>, confirme en la Terminal que está activo IGTF y verifique que los pagos en divisa entren a una cuenta bancaria en <code>USD</code> (ej. <code>CASH-POS</code>).</td>
			</tr>
			<tr class="oddeven">
				<td><code>Este documento ya fue impreso fiscalmente</code></td>
				<td>Protección antifraude / SENIAT para evitar duplicar facturas fiscales de un mismo comprobante.</td>
				<td>Utilice el botón verde <strong>Copia Fiscal #XXXXXXXX</strong> en TakePOS o en la ficha de factura.</td>
			</tr>
			<tr class="oddeven">
				<td>Documento abierto atascado tras error de papel</td>
				<td>Falta de papel térmico durante la impresión de líneas.</td>
				<td>Coloque un rollo nuevo y presione <strong>Anular Transacción Abierta (CMD 7)</strong> en la Consola Fiscal antes de reintentar la impresión.</td>
			</tr>
		</table>
	</div>
</div>
<?php

// Page end
print dol_get_fiche_end();
llxFooter();
$db->close();

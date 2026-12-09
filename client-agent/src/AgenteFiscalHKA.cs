using System;
using System.Collections.Generic;
using System.Drawing;
using System.IO;
using System.IO.Ports;
using System.Net;
using System.Net.Sockets;
using System.Text;
using System.Threading;
using System.Windows.Forms;
using TfhkaNet.IF;
using TfhkaNet.IF.VE;

namespace FiscalPrnAgent
{
    internal static class Program
    {
        [STAThread]
        private static int Main(string[] args)
        {
            string baseDir = AppDomain.CurrentDomain.BaseDirectory;
            AgentConfig cfg = AgentConfig.Load(Path.Combine(baseDir, "settings.ini"), args);
            AgentLogger logger = new AgentLogger(Path.Combine(baseDir, cfg.LogFile));

            logger.Info("Starting AgenteFiscalHKA (bind=" + cfg.TcpBind + ":" + cfg.TcpPort + ", com=" + cfg.ComPort + ", dryRun=" + cfg.DryRun + ", headless=" + cfg.Headless + ")");

            FiscalBridgeServer server = new FiscalBridgeServer(cfg, logger);
            if (!server.Start())
            {
                logger.Error("Unable to start bridge server: " + server.LastError);
                if (cfg.Headless)
                {
                    Console.Error.WriteLine("ERROR: " + server.LastError);
                    return 2;
                }
            }

            if (cfg.Headless)
            {
                Console.WriteLine("LISTENING " + cfg.TcpBind + ":" + cfg.TcpPort);
                Console.Out.Flush();
                using (ManualResetEvent waitHandle = new ManualResetEvent(false))
                {
                    Console.CancelKeyPress += delegate (object sender, ConsoleCancelEventArgs e)
                    {
                        e.Cancel = true;
                        waitHandle.Set();
                    };
                    waitHandle.WaitOne();
                }
                server.Stop();
                return 0;
            }

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            using (TrayApplicationContext tray = new TrayApplicationContext(cfg, logger, server, baseDir))
            {
                Application.Run(tray);
            }
            server.Stop();
            return 0;
        }
    }

    internal sealed class AgentConfig
    {
        public string ComPort = "AUTO";
        public string TcpBind = "0.0.0.0";
        public int TcpPort = 8090;
        public int AutoStart = 1;
        public bool DryRun = false;
        public bool Headless = false;
        public string LogFile = "agente_fiscal.log";

        public static AgentConfig Load(string iniPath, string[] args)
        {
            AgentConfig cfg = new AgentConfig();
            if (File.Exists(iniPath))
            {
                foreach (string rawLine in File.ReadAllLines(iniPath))
                {
                    string line = rawLine.Trim();
                    if (line.Length == 0 || line.StartsWith("#") || line.StartsWith(";") || line.StartsWith("["))
                    {
                        continue;
                    }
                    int eq = line.IndexOf('=');
                    if (eq <= 0)
                    {
                        continue;
                    }
                    string k = line.Substring(0, eq).Trim();
                    string v = line.Substring(eq + 1).Trim();
                    if (k.Equals("ComPort", StringComparison.OrdinalIgnoreCase) && v.Length > 0) cfg.ComPort = v;
                    else if (k.Equals("TcpBind", StringComparison.OrdinalIgnoreCase) && v.Length > 0) cfg.TcpBind = v;
                    else if (k.Equals("TcpPort", StringComparison.OrdinalIgnoreCase)) int.TryParse(v, out cfg.TcpPort);
                    else if (k.Equals("AutoStart", StringComparison.OrdinalIgnoreCase)) int.TryParse(v, out cfg.AutoStart);
                    else if (k.Equals("DryRun", StringComparison.OrdinalIgnoreCase)) cfg.DryRun = (v == "1" || v.Equals("true", StringComparison.OrdinalIgnoreCase));
                    else if (k.Equals("LogFile", StringComparison.OrdinalIgnoreCase) && v.Length > 0) cfg.LogFile = v;
                }
            }

            if (args != null)
            {
                foreach (string arg in args)
                {
                    if (arg.Equals("--headless", StringComparison.OrdinalIgnoreCase)) cfg.Headless = true;
                    else if (arg.Equals("--dry-run", StringComparison.OrdinalIgnoreCase)) cfg.DryRun = true;
                    else if (arg.StartsWith("--host=", StringComparison.OrdinalIgnoreCase)) cfg.TcpBind = arg.Substring(7).Trim();
                    else if (arg.StartsWith("--port=", StringComparison.OrdinalIgnoreCase)) int.TryParse(arg.Substring(7).Trim(), out cfg.TcpPort);
                    else if (arg.StartsWith("--com=", StringComparison.OrdinalIgnoreCase)) cfg.ComPort = arg.Substring(6).Trim();
                }
            }

            if (cfg.TcpPort <= 0 || cfg.TcpPort > 65535)
            {
                cfg.TcpPort = 8090;
            }
            return cfg;
        }
    }

    internal sealed class AgentLogger
    {
        private readonly string _path;
        private readonly object _lock = new object();

        public AgentLogger(string path)
        {
            _path = path;
        }

        public string LogPath { get { return _path; } }

        public void Info(string msg) { Write("INFO", msg); }
        public void Error(string msg) { Write("ERROR", msg); }

        private void Write(string level, string msg)
        {
            try
            {
                lock (_lock)
                {
                    FileInfo fi = new FileInfo(_path);
                    if (fi.Exists && fi.Length > 2 * 1024 * 1024)
                    {
                        string backup = _path + ".old";
                        if (File.Exists(backup)) File.Delete(backup);
                        File.Move(_path, backup);
                    }
                    File.AppendAllText(_path, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss.fff") + " [" + level + "] " + msg + Environment.NewLine, Encoding.UTF8);
                }
            }
            catch
            {
                // Ignore logging IO failures so print path never blocks
            }
        }
    }

    internal sealed class FiscalBridgeServer
    {
        private readonly AgentConfig _cfg;
        private readonly AgentLogger _logger;
        private readonly object _printerLock = new object();
        private Tfhka _printer;
        private string _activeComPort = "";
        private TcpListener _listener;
        private Thread _acceptThread;
        private volatile bool _running = false;
        private int _dryInvoiceCounter = 0;

        public string LastError { get; private set; }
        public string ActiveComPort { get { return _activeComPort; } }
        public bool IsListening { get { return _running; } }

        public FiscalBridgeServer(AgentConfig cfg, AgentLogger logger)
        {
            _cfg = cfg;
            _logger = logger;
            LastError = "";
        }

        public bool Start()
        {
            try
            {
                if (!_cfg.DryRun && _cfg.AutoStart != 0)
                {
                    ReconnectSerial();
                }

                IPAddress bindAddr = IPAddress.Any;
                if (!string.IsNullOrEmpty(_cfg.TcpBind) && _cfg.TcpBind != "0.0.0.0")
                {
                    bindAddr = IPAddress.Parse(_cfg.TcpBind);
                }
                _listener = new TcpListener(bindAddr, _cfg.TcpPort);
                _listener.Start(64);
                _running = true;

                _acceptThread = new Thread(AcceptLoop);
                _acceptThread.IsBackground = true;
                _acceptThread.Start();
                return true;
            }
            catch (Exception ex)
            {
                LastError = ex.Message;
                _logger.Error("Start failed: " + ex);
                return false;
            }
        }

        public void Stop()
        {
            _running = false;
            try { if (_listener != null) _listener.Stop(); } catch { }
            lock (_printerLock)
            {
                try { if (_printer != null) _printer.CloseFpCtrl(); } catch { }
                _printer = null;
                _activeComPort = "";
            }
        }

        public bool ReconnectSerial()
        {
            if (_cfg.DryRun)
            {
                _activeComPort = "DRY-RUN";
                return true;
            }

            lock (_printerLock)
            {
                if (_printer == null)
                {
                    _printer = new Tfhka();
                    _printer.SendCmdRetryAttempts = 2;
                }
                try { _printer.CloseFpCtrl(); } catch { }
                _activeComPort = "";

                List<string> candidates = new List<string>();
                if (!_cfg.ComPort.Equals("AUTO", StringComparison.OrdinalIgnoreCase))
                {
                    candidates.Add(_cfg.ComPort);
                }
                else
                {
                    string[] ports = SerialPort.GetPortNames();
                    Array.Sort(ports, StringComparer.OrdinalIgnoreCase);
                    candidates.AddRange(ports);
                }

                foreach (string port in candidates)
                {
                    try
                    {
                        if (_printer.OpenFpCtrl(port))
                        {
                            if (_printer.CheckFPrinter())
                            {
                                _activeComPort = port;
                                _logger.Info("Connected TFHKA printer on " + port);
                                return true;
                            }
                            _printer.CloseFpCtrl();
                        }
                    }
                    catch (Exception ex)
                    {
                        _logger.Error("COM probe failed on " + port + ": " + ex.Message);
                    }
                }
                _logger.Error("No TFHKA printer detected (requested=" + _cfg.ComPort + ")");
                return false;
            }
        }

        private void AcceptLoop()
        {
            while (_running)
            {
                try
                {
                    TcpClient client = _listener.AcceptTcpClient();
                    Thread worker = new Thread(delegate () { HandleClient(client); });
                    worker.IsBackground = true;
                    worker.Start();
                }
                catch (SocketException)
                {
                    if (!_running) break;
                }
                catch (Exception ex)
                {
                    _logger.Error("AcceptLoop error: " + ex.Message);
                    if (!_running) break;
                }
            }
        }

        private void HandleClient(TcpClient client)
        {
            try
            {
                using (client)
                {
                    client.ReceiveTimeout = 35000;
                    client.SendTimeout = 35000;
                    NetworkStream stream = client.GetStream();
                    MemoryStream packetBuf = new MemoryStream();
                    byte[] chunk = new byte[2048];

                    while (_running)
                    {
                        int read = stream.Read(chunk, 0, chunk.Length);
                        if (read <= 0)
                        {
                            break;
                        }
                        for (int i = 0; i < read; i++)
                        {
                            byte b = chunk[i];
                            if (b == 0)
                            {
                                string rawPacket = Encoding.UTF8.GetString(packetBuf.ToArray());
                                packetBuf.SetLength(0);
                                string response = ProcessPacket(rawPacket);
                                byte[] outBytes = Encoding.UTF8.GetBytes("Resultado:" + response + "\0");
                                stream.Write(outBytes, 0, outBytes.Length);
                                stream.Flush();
                            }
                            else
                            {
                                packetBuf.WriteByte(b);
                            }
                        }
                    }
                }
            }
            catch (IOException)
            {
                // Client disconnected normally or timed out
            }
            catch (Exception ex)
            {
                _logger.Error("HandleClient exception: " + ex.Message);
            }
        }

        private string ProcessPacket(string rawPacket)
        {
            int sep = rawPacket.IndexOf(':');
            string cmd = sep >= 0 ? rawPacket.Substring(0, sep).Trim() : rawPacket.Trim();
            string payload = sep >= 0 ? rawPacket.Substring(sep + 1) : "";

            if (_cfg.DryRun)
            {
                return HandleDryRun(cmd, payload);
            }

            lock (_printerLock)
            {
                try
                {
                    if (_printer == null || string.IsNullOrEmpty(_activeComPort))
                    {
                        if (!ReconnectSerial())
                        {
                            return "False";
                        }
                    }

                    switch (cmd)
                    {
                        case "CheckFprinter()":
                            return _printer.CheckFPrinter().ToString();

                        case "SendCmd()":
                            bool ok = _printer.SendCmd(payload);
                            if (!ok) _logger.Error("SendCmd rejected: " + payload);
                            return ok.ToString();

                        case "ReadFpStatus()":
                            PrinterStatus st = _printer.GetPrinterStatus();
                            return st.PrinterStatusCode + "|" + st.PrinterStatusDescription + "|" + st.PrinterErrorCode + "|" + st.PrinterErrorDescription;

                        case "UploadStatus()":
                            return BuildStatusResponse(payload);

                        case "UploadReport()":
                            return BuildReportResponse(payload);

                        default:
                            return "Comando desconocido";
                    }
                }
                catch (Exception ex)
                {
                    _logger.Error("Command " + cmd + " failed: " + ex.Message);
                    return "Error";
                }
            }
        }

        private string BuildStatusResponse(string code)
        {
            switch (code.Trim().ToUpperInvariant())
            {
                case "S1":
                    S1PrinterData s1 = _printer.GetS1PrinterData();
                    return s1.CashierNumber + "|" + s1.TotalDailySales + "|" + s1.LastInvoiceNumber + "|"
                        + s1.QuantityOfInvoicesToday + "|" + s1.LastDebitNoteNumber + "|" + s1.QuantityOfDebitNotesToday + "|"
                        + s1.LastCreditNoteNumber + "|" + s1.QuantityOfCreditNotesToday + "|" + s1.LastNonFiscalDocNumber + "|"
                        + s1.QuantityNonFiscalDocuments + "|" + s1.AuditReportsCounter + "|" + s1.DailyClosureCounter + "|"
                        + s1.RIF + "|" + s1.RegisteredMachineNumber + "|"
                        + s1.CurrentPrinterDateTime.ToString("HH:mm:ss") + "|" + s1.CurrentPrinterDateTime.ToString("dd-MM-yy");

                case "S2":
                    S2PrinterData s2 = _printer.GetS2PrinterData();
                    return s2.SubTotalBases + "|" + s2.SubTotalTax + "|" + s2.QuantityArticles + "|"
                        + s2.AmountPayable + "|" + s2.NumberPaymentsMade + "|" + s2.TypeDocument;

                case "S3":
                    S3PrinterData s3 = _printer.GetS3PrinterData();
                    return s3.TypeTax1 + "|" + s3.Tax1 + "|" + s3.TypeTax2 + "|" + s3.Tax2 + "|"
                        + s3.TypeTax3 + "|" + s3.Tax3 + "|" + s3.AllSystemFlags;

                case "S4":
                    S4PrinterData s4 = _printer.GetS4PrinterData();
                    List<string> vals = new List<string>();
                    foreach (double v in s4.AccumulatedMountsAllMeansOfPayment)
                    {
                        vals.Add(v.ToString(System.Globalization.CultureInfo.InvariantCulture));
                    }
                    return string.Join("|", vals.ToArray());

                case "S5":
                    S5PrinterData s5 = _printer.GetS5PrinterData();
                    return s5.RIF + "|" + s5.RegisteredMachineNumber + "|" + s5.AuditMemoryNumber + "|"
                        + s5.AuditMemoryTotalCapacity + "|" + s5.AuditMemoryFreeCapacity + "|" + s5.NumberRegisteredDocuments;

                default:
                    return "Error";
            }
        }

        private string BuildReportResponse(string code)
        {
            ReportData rep = null;
            string norm = code.Trim().ToUpperInvariant();
            if (norm == "U0X") rep = _printer.GetXReport();
            else if (norm == "U0Z") rep = _printer.GetZReport();
            if (rep == null) return "Error";

            return rep.NumberOfLastZReport + "|"
                + rep.ZReportDate.Date.ToShortDateString() + "|"
                + rep.ZReportDate.TimeOfDay + "|"
                + rep.NumberOfLastInvoice + "|"
                + rep.LastInvoiceDate.Date.ToShortDateString() + "|"
                + rep.LastInvoiceDate.TimeOfDay + "|"
                + rep.NumberOfLastCreditNote + "|"
                + rep.NumberOfLastDebitNote + "|"
                + rep.NumberOfLastNonFiscal + "|"
                + rep.FreeSalesTax + "|"
                + rep.GeneralRate1Sale + "|" + rep.GeneralRate1Tax + "|"
                + rep.ReducedRate2Sale + "|" + rep.ReducedRate2Tax + "|"
                + rep.AdditionalRate3Sale + "|" + rep.AdditionalRate3Tax + "|"
                + rep.FreeTaxDebit + "|"
                + rep.GeneralRateDebit + "|" + rep.GeneralRateTaxDebit + "|"
                + rep.ReducedRateDebit + "|" + rep.ReducedRateTaxDebit + "|"
                + rep.AdditionalRateDebit + "|" + rep.AdditionalRateTaxDebit + "|"
                + rep.FreeTaxDevolution + "|"
                + rep.GeneralRateDevolution + "|" + rep.GeneralRateTaxDevolution + "|"
                + rep.ReducedRateDevolution + "|" + rep.ReducedRateTaxDevolution + "|"
                + rep.AdditionalRateDevolution + "|" + rep.AdditionalRateTaxDevolution;
        }

        private string HandleDryRun(string cmd, string payload)
        {
            switch (cmd)
            {
                case "CheckFprinter()":
                    return "True";
                case "ReadFpStatus()":
                    return "4|En modo fiscal y en espera|0|Sin error";
                case "SendCmd()":
                    if (payload.StartsWith("1") || payload.StartsWith("2") || payload == "3")
                    {
                        _dryInvoiceCounter++;
                    }
                    return "True";
                case "UploadStatus()":
                    switch (payload.Trim().ToUpperInvariant())
                    {
                        case "S1":
                            string lastInv = Math.Max(1, _dryInvoiceCounter).ToString("D8");
                            return "01|1500.00|" + lastInv + "|1|00000000|0|00000000|0|00000000|0|1|1|J-00000000-0|Z7C9990001|12:00:00|08-12-26";
                        case "S2":
                            return "100.00|16.00|1|116.00|1|1";
                        case "S3":
                            return "1|16.00|2|8.00|3|31.00|00000000000000000000000000000000000000000000000001";
                        case "S4":
                            return "116.00|0|0|0";
                        case "S5":
                            return "J-00000000-0|Z7C9990001|1|512|500|1";
                        default:
                            return "Error";
                    }
                case "UploadReport()":
                    return "1|08/12/2026|12:00:00|00000001|08/12/2026|12:00:00|00000000|00000000|00000000|100.00|100.00|16.00|0|0|0|0|0|0|0|0|0|0|0|0|0|0|0|0|0|0";
                default:
                    return "Comando desconocido";
            }
        }
    }

    internal sealed class TrayApplicationContext : ApplicationContext
    {
        private readonly NotifyIcon _trayIcon;
        private readonly FiscalBridgeServer _server;
        private readonly AgentLogger _logger;
        private readonly AgentConfig _cfg;

        public TrayApplicationContext(AgentConfig cfg, AgentLogger logger, FiscalBridgeServer server, string baseDir)
        {
            _cfg = cfg;
            _logger = logger;
            _server = server;

            ContextMenuStrip menu = new ContextMenuStrip();
            menu.Items.Add("Estado TCP " + cfg.TcpBind + ":" + cfg.TcpPort).Enabled = false;
            menu.Items.Add("Reconectar Puerto COM", null, delegate
            {
                bool ok = _server.ReconnectSerial();
                ShowBalloon("TFHKA Bridge", ok ? ("Conectado en " + _server.ActiveComPort) : "No se detectó impresora TFHKA", ok ? ToolTipIcon.Info : ToolTipIcon.Warning);
            });
            menu.Items.Add("Abrir Log", null, delegate
            {
                try { System.Diagnostics.Process.Start("notepad.exe", _logger.LogPath); } catch { }
            });
            menu.Items.Add(new ToolStripSeparator());
            menu.Items.Add("Salir", null, delegate
            {
                _trayIcon.Visible = false;
                Application.Exit();
            });

            _trayIcon = new NotifyIcon();
            _trayIcon.Icon = SystemIcons.Application;
            _trayIcon.Text = "AgenteFiscalHKA (" + cfg.TcpPort + ")";
            _trayIcon.ContextMenuStrip = menu;
            _trayIcon.Visible = true;
            ShowBalloon("AgenteFiscalHKA activo", "Escuchando en " + cfg.TcpBind + ":" + cfg.TcpPort + " (COM: " + (string.IsNullOrEmpty(_server.ActiveComPort) ? "pendiente" : _server.ActiveComPort) + ")", ToolTipIcon.Info);
        }

        private void ShowBalloon(string title, string text, ToolTipIcon icon)
        {
            try { _trayIcon.ShowBalloonTip(3000, title, text, icon); } catch { }
        }
    }
}

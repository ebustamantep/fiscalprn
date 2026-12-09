AGENTE FISCAL TFHKA PARA CAJA POS (WINDOWS 10 / 11)
===================================================

Requisitos en la PC Caja (sin permisos de Administrador requeridos para ejecutar):
1. Driver USB-Serial (Prolific / FTDI / CH340 / CDC) instalado para que Windows asigne un puerto COMx a la impresora TFHKA.
2. .NET Framework 4.8 (ya viene incluido en Windows 10/11). No requiere .NET Desktop Runtime adicional.

Instalacion:
1. Descomprima todos los archivos de este ZIP en una carpeta fija, por ejemplo: C:\FiscalPrnAgent\
   (Debe conservar juntos: AgenteFiscalHKA.exe, AgenteFiscalHKA.exe.config, TfhkaNet.dll y settings.ini).
2. Verifique settings.ini:
   - ComPort=AUTO (detecta automaticamente el puerto COM, o especifique ej. COM3).
   - TcpBind=0.0.0.0 (permite conexion desde servidor Dolibarr LAN/VPN o 127.0.0.1).
   - TcpPort=8090 (debe coincidir con el puerto configurado en Dolibarr -> Terminales Fiscales).
3. Ejecute AgenteFiscalHKA.exe (aparecera el icono en la bandeja del reloj sin ventana bloqueante ni UAC).
4. Permita el puerto TCP 8090 entrante en el Firewall de Windows si Dolibarr corre en un servidor remoto.
5. Para inicio automatico al encender Windows: presione Win+R -> shell:startup -> cree un acceso directo a AgenteFiscalHKA.exe.

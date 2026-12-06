<?php
// Service rules library. Each rule recognises a service on a device from evidence the scan already collects:
//   svc  = Windows service name (case-insensitive; * at the end matches any ending)      -> strong
//   role = installed Windows feature / IIS site / share / DHCP / DNS from the opt-in roles scan -> strong
//   sw   = installed software name contains the text                                       -> medium
//   port = listening TCP port, optionally with the process name that owns it                -> medium with the process, weak alone
// Confidence: strong evidence = high; software or port+process = medium; a bare port = low; two kinds of evidence raise it one level.
// Format: key => [label, category, [signals]]. A signal is [type, pattern] or [type, port, process-or-null].
return [
    'ad_ds'        => ['Active Directory domain controller', 'Directory', [['svc', 'NTDS'], ['role', 'feature:AD-Domain-Services']]],
    'adfs'         => ['Active Directory Federation Services', 'Directory', [['svc', 'adfssrv'], ['role', 'feature:ADFS-Federation']]],
    'adcs'         => ['Certificate authority (AD CS)', 'Security', [['svc', 'CertSvc'], ['role', 'feature:ADCS-Cert-Authority']]],
    'dns'          => ['DNS server', 'Infrastructure', [['svc', 'DNS'], ['role', 'feature:DNS'], ['role', 'dns_zone:*']]],
    'dhcp'         => ['DHCP server', 'Infrastructure', [['svc', 'DHCPServer'], ['role', 'feature:DHCP'], ['role', 'dhcp_scope:*']]],
    'npas'         => ['Network policy / RADIUS server', 'Security', [['svc', 'IAS'], ['role', 'feature:NPAS']]],
    'file_server'  => ['File server (shares)', 'Files', [['role', 'feature:FS-FileServer'], ['role', 'share:*']]],
    'print_server' => ['Print server', 'Files', [['role', 'feature:Print-Server']]],
    'iis'          => ['Web server (IIS)', 'Web', [['svc', 'W3SVC'], ['role', 'feature:Web-Server'], ['role', 'iis_site:*']]],
    'apache'       => ['Web server (Apache)', 'Web', [['svc', 'Apache*'], ['port', 80, 'httpd'], ['port', 443, 'httpd'], ['port', 80, 'apache']]],
    'nginx'        => ['Web server (nginx)', 'Web', [['svc', 'nginx*'], ['port', 80, 'nginx'], ['port', 443, 'nginx']]],
    'tomcat'       => ['Application server (Tomcat)', 'Web', [['svc', 'Tomcat*'], ['sw', 'Apache Tomcat']]],
    'sql_server'   => ['Database (SQL Server)', 'Database', [['svc', 'MSSQLSERVER'], ['svc', 'MSSQL$*'], ['port', 1433, 'sqlservr']]],
    'mysql'        => ['Database (MySQL / MariaDB)', 'Database', [['svc', 'MySQL*'], ['svc', 'MariaDB*'], ['port', 3306, 'mysqld'], ['port', 3306, 'mariadbd']]],
    'postgres'     => ['Database (PostgreSQL)', 'Database', [['svc', 'postgresql*'], ['port', 5432, 'postgres']]],
    'oracle'       => ['Database (Oracle)', 'Database', [['svc', 'OracleService*'], ['port', 1521, 'tnslsnr']]],
    'mongodb'      => ['Database (MongoDB)', 'Database', [['svc', 'MongoDB'], ['port', 27017, 'mongod']]],
    'redis'        => ['Cache (Redis)', 'Database', [['svc', 'Redis'], ['port', 6379, 'redis-server']]],
    'elastic'      => ['Search (Elasticsearch)', 'Database', [['svc', 'elasticsearch*'], ['port', 9200, null]]],
    'exchange'     => ['Mail server (Exchange)', 'Messaging', [['svc', 'MSExchangeIS'], ['svc', 'MSExchangeTransport'], ['sw', 'Microsoft Exchange Server']]],
    'smtp'         => ['SMTP relay', 'Messaging', [['role', 'feature:SMTP-Server'], ['svc', 'SMTPSVC']]],
    'rabbitmq'     => ['Message broker (RabbitMQ)', 'Messaging', [['svc', 'RabbitMQ'], ['port', 5672, 'beam.smp']]],
    'hyperv'       => ['Virtualization host (Hyper-V)', 'Virtualization', [['svc', 'vmms'], ['role', 'feature:Hyper-V']]],
    'vcenter'      => ['Virtualization management (VMware vCenter)', 'Virtualization', [['svc', 'vpxd'], ['sw', 'VMware vCenter']]],
    'docker'       => ['Container host (Docker)', 'Virtualization', [['svc', 'docker'], ['svc', 'com.docker.service'], ['sw', 'Docker Desktop']]],
    'kubernetes'   => ['Container platform (Kubernetes node)', 'Virtualization', [['svc', 'kubelet']]],
    'rds'          => ['Remote Desktop session host', 'Access', [['role', 'feature:RDS-RD-Server']]],
    'rdgw'         => ['Remote Desktop gateway', 'Access', [['role', 'feature:RDS-Gateway']]],
    'wsus'         => ['Update server (WSUS)', 'Management', [['svc', 'WsusService'], ['role', 'feature:UpdateServices']]],
    'sccm'         => ['Endpoint management (Configuration Manager)', 'Management', [['svc', 'SMS_EXECUTIVE'], ['sw', 'Configuration Manager']]],
    'veeam'        => ['Backup (Veeam)', 'Backup', [['svc', 'VeeamBackupSvc'], ['sw', 'Veeam Backup']]],
    'wsb'          => ['Backup (Windows Server Backup)', 'Backup', [['role', 'feature:Windows-Server-Backup']]],
    'splunk'       => ['Logging (Splunk)', 'Monitoring', [['svc', 'splunkd']]],
    'zabbix'       => ['Monitoring (Zabbix server)', 'Monitoring', [['svc', 'Zabbix Server']]],
    'jenkins'      => ['Build server (Jenkins)', 'Management', [['svc', 'Jenkins']]],
];

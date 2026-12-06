<?php
// Bundled end-of-support reference dates: [kind, pattern, label, date]. kind = os (matched against the device's operating system name) or
// software (matched against installed software names); pattern = case-insensitive "contains", "|" between alternatives.
// These are reference dates entered from vendor lifecycle announcements. VENDORS CHANGE THEM and the date can differ by edition: check them on the
// vendor's lifecycle page before acting, and correct or add your own under Warranty & End-of-life > Reference dates (your entries win over these).
return [
    ['os', 'Windows 7', 'Windows 7', '2020-01-14'],
    ['os', 'Windows 8.1', 'Windows 8.1', '2023-01-10'],
    ['os', 'Windows 10', 'Windows 10', '2025-10-14'],
    ['os', 'Windows Server 2008', 'Windows Server 2008 / 2008 R2', '2020-01-14'],
    ['os', 'Windows Server 2012', 'Windows Server 2012 / 2012 R2', '2023-10-10'],
    ['os', 'Windows Server 2016', 'Windows Server 2016', '2027-01-12'],
    ['os', 'Windows Server 2019', 'Windows Server 2019', '2029-01-09'],
    ['os', 'Windows Server 2022', 'Windows Server 2022', '2031-10-14'],
    ['os', 'Windows Server 2025', 'Windows Server 2025', '2034-10-10'],
    ['software', 'SQL Server 2012', 'SQL Server 2012', '2022-07-12'],
    ['software', 'SQL Server 2014', 'SQL Server 2014', '2024-07-09'],
    ['software', 'SQL Server 2016', 'SQL Server 2016', '2026-07-14'],
    ['software', 'SQL Server 2017', 'SQL Server 2017', '2027-10-12'],
    ['software', 'SQL Server 2019', 'SQL Server 2019', '2030-01-08'],
    ['software', 'Office 2013|Office Professional Plus 2013|Office Standard 2013', 'Microsoft Office 2013', '2023-04-11'],
    ['software', 'Office 2016|Office Professional Plus 2016|Office Standard 2016', 'Microsoft Office 2016', '2025-10-14'],
    ['software', 'Office 2019|Office Professional Plus 2019|Office Standard 2019', 'Microsoft Office 2019', '2025-10-14'],
    ['software', 'Exchange Server 2013', 'Exchange Server 2013', '2023-04-11'],
    ['software', 'Exchange Server 2016', 'Exchange Server 2016', '2025-10-14'],
    ['software', 'Exchange Server 2019', 'Exchange Server 2019', '2025-10-14'],
];

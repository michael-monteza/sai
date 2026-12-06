<?php
// Built-in asset type detection rules: [field, pattern, type key, priority]. Fields: model, manufacturer, machine_type, os, mac_prefix, hostname, port.
// A pattern is case-insensitive "contains" with "|" between alternatives; for hostname each word must equal a part of the name split at - _ . (trailing digits ignored, so SW matches SW01 and core-sw-2 but not LAPTOP); for port it is a list of port numbers.
// The highest priority that matches wins; a company's own rules (Asset Types > Detection rules) start at 100 and win over these.
return [
    ['model', 'Virtual Machine|VMware|VirtualBox|KVM|Hyper-V|QEMU|Virtual Platform', 'virtual_machine', 60],
    ['manufacturer', 'VMware|QEMU|Xen|innotek|Parallels', 'virtual_machine', 60],
    ['model', 'PowerEdge|ProLiant|ThinkSystem|PRIMERGY|SuperServer|Rack Server', 'server', 50],
    ['model', 'Latitude|ThinkPad|EliteBook|ProBook|MacBook|Surface Laptop|XPS|Precision Mobile|Spectre|Zenbook|Notebook', 'laptop', 50],
    ['model', 'OptiPlex|ThinkCentre|EliteDesk|ProDesk|Precision Tower|iMac|Mac mini|Mac Studio|Desktop', 'workstation', 50],
    ['machine_type', 'laptop|notebook', 'laptop', 45],
    ['machine_type', 'server', 'server', 45],
    ['machine_type', 'desktop', 'workstation', 45],
    ['os', 'Windows Server|ESXi|Proxmox|Ubuntu Server', 'server', 40],
    ['os', 'RouterOS|EdgeOS|VyOS', 'router', 40],
    ['os', 'FortiOS|PAN-OS|pfSense|OPNsense|ASA|SonicOS', 'firewall', 40],
    ['os', 'Cisco IOS|NX-OS|JunOS|ArubaOS-Switch|ProCurve', 'switch', 40],
    ['os', 'DSM|QNAP|QTS|TrueNAS|FreeNAS|Synology', 'nas', 40],
    ['os', 'Android', 'smartphone', 40],
    ['os', 'iPhone OS|Apple iOS', 'smartphone', 40],
    ['os', 'iPadOS', 'tablet', 40],
    ['os', 'Windows 10|Windows 11|Windows 8|Windows 7|macOS|Mac OS X', 'workstation', 30],
    ['hostname', 'PRN|PRINTER|MFP', 'printer', 30],
    ['hostname', 'SW|SWITCH', 'switch', 30],
    ['hostname', 'FW|FIREWALL', 'firewall', 30],
    ['hostname', 'AP|WAP', 'access_point', 30],
    ['hostname', 'CAM|CCTV|NVR', 'cctv_camera', 30],
    ['hostname', 'UPS', 'ups', 30],
    ['port', '9100,515,631', 'printer', 20],
    ['port', '554', 'cctv_camera', 20],
    ['port', '5060,5061', 'ip_phone', 20],
    ['port', '3306,1433,5432,1521', 'database', 15],
];

<?php
// Asset taxonomy: 12 categories, 38 types. A type has a label, a Font Awesome icon and aliases (extra names that map to it on import and
// when old free-text values are classified). Add or rename here; assets keep working because they store the type key.
return [
    'computers' => ['label' => 'Computers', 'icon' => 'fa-computer', 'types' => [
        'workstation' => ['Workstation', 'fa-desktop', ['desktop', 'pc', 'desktop pc', 'computer', 'workstation pc']],
        'laptop' => ['Laptop', 'fa-laptop', ['notebook', 'ultrabook', 'macbook']],
        'server' => ['Server', 'fa-server', ['physical server', 'rack server', 'blade', 'blade server']],
        'virtual_machine' => ['Virtual machine', 'fa-cubes', ['vm', 'virtual server', 'virtual', 'virtual machine']],
        'thin_client' => ['Thin client', 'fa-tv', ['thinclient', 'zero client', 'kiosk']],
    ]],
    'mobile' => ['label' => 'Mobile devices', 'icon' => 'fa-mobile-screen', 'types' => [
        'smartphone' => ['Smartphone', 'fa-mobile-screen-button', ['phone', 'mobile', 'mobile phone', 'cellphone', 'iphone', 'android']],
        'tablet' => ['Tablet', 'fa-tablet-screen-button', ['ipad']],
        'mobile_hotspot' => ['Mobile hotspot', 'fa-wifi', ['mifi', 'hotspot', 'lte router', 'dongle']],
    ]],
    'network' => ['label' => 'Network', 'icon' => 'fa-network-wired', 'types' => [
        'router' => ['Router', 'fa-route', ['gateway']],
        'switch' => ['Switch', 'fa-arrows-left-right-to-line', ['network switch', 'l2 switch', 'l3 switch']],
        'firewall' => ['Firewall', 'fa-fire-flame-curved', ['utm', 'ngfw']],
        'access_point' => ['Wireless access point', 'fa-tower-broadcast', ['access point', 'ap', 'wifi ap', 'wireless ap', 'wlan']],
        'load_balancer' => ['Load balancer', 'fa-scale-balanced', ['adc', 'lb']],
        'network_appliance' => ['Network appliance', 'fa-sitemap', ['appliance', 'vpn gateway', 'proxy', 'network device', 'modem']],
    ]],
    'storage' => ['label' => 'Storage', 'icon' => 'fa-hard-drive', 'types' => [
        'nas' => ['NAS', 'fa-hard-drive', ['network attached storage', 'file server appliance']],
        'san' => ['SAN / storage array', 'fa-database', ['san', 'storage array', 'storage']],
        'backup_appliance' => ['Backup appliance', 'fa-box-archive', ['tape library', 'backup device', 'tape']],
    ]],
    'printing' => ['label' => 'Printing and scanning', 'icon' => 'fa-print', 'types' => [
        'printer' => ['Printer', 'fa-print', ['mfp', 'multifunction', 'multi function printer', 'copier', 'plotter']],
        'scanner' => ['Scanner', 'fa-barcode', ['document scanner', 'barcode scanner']],
        'label_printer' => ['Label printer', 'fa-tag', ['receipt printer', 'thermal printer']],
    ]],
    'peripherals' => ['label' => 'Peripherals', 'icon' => 'fa-keyboard', 'types' => [
        'monitor' => ['Monitor', 'fa-display', ['display', 'screen', 'tv', 'projector']],
        'docking_station' => ['Docking station', 'fa-plug', ['dock', 'port replicator']],
        'peripheral' => ['Peripheral', 'fa-keyboard', ['keyboard', 'mouse', 'headset', 'webcam', 'usb device', 'accessory']],
    ]],
    'telecom' => ['label' => 'Telephony and conferencing', 'icon' => 'fa-phone', 'types' => [
        'ip_phone' => ['IP phone', 'fa-phone-volume', ['voip phone', 'desk phone', 'phone handset']],
        'conference_device' => ['Conferencing device', 'fa-video', ['video conference', 'conference phone', 'meeting room', 'teams room']],
        'pbx' => ['PBX / voice gateway', 'fa-phone-flip', ['pbx', 'voice gateway', 'telephone exchange']],
    ]],
    'security_devices' => ['label' => 'Security devices', 'icon' => 'fa-shield-halved', 'types' => [
        'cctv_camera' => ['CCTV camera', 'fa-video', ['camera', 'ip camera', 'cctv', 'nvr', 'dvr']],
        'access_control' => ['Access control', 'fa-id-card-clip', ['door controller', 'badge reader', 'card reader', 'biometric']],
        'security_appliance' => ['Security appliance', 'fa-user-shield', ['ids', 'ips', 'siem appliance', 'hsm']],
    ]],
    'power' => ['label' => 'Power and environment', 'icon' => 'fa-bolt', 'types' => [
        'ups' => ['UPS', 'fa-car-battery', ['battery backup', 'uninterruptible power supply']],
        'pdu' => ['PDU', 'fa-plug-circle-bolt', ['power distribution unit', 'power strip']],
        'environmental_sensor' => ['Environmental sensor', 'fa-temperature-half', ['temperature sensor', 'humidity sensor', 'hvac', 'air conditioner', 'sensor']],
    ]],
    'iot_ot' => ['label' => 'IoT and operational technology', 'icon' => 'fa-microchip', 'types' => [
        'iot_device' => ['IoT device', 'fa-microchip', ['iot', 'smart device', 'smart tv', 'embedded']],
        'ot_controller' => ['OT controller', 'fa-gears', ['plc', 'scada', 'rtu', 'industrial controller', 'ot']],
    ]],
    'software_cloud' => ['label' => 'Software and cloud', 'icon' => 'fa-cloud', 'types' => [
        'application' => ['Application', 'fa-window-maximize', ['software', 'app', 'saas', 'web application', 'business application']],
        'database' => ['Database', 'fa-database', ['db', 'sql server', 'database instance']],
        'cloud_service' => ['Cloud service', 'fa-cloud', ['cloud', 'cloud resource', 'subscription', 'paas', 'iaas']],
    ]],
    'other' => ['label' => 'Other', 'icon' => 'fa-box', 'types' => [
        'other' => ['Other', 'fa-box', ['misc', 'miscellaneous', 'unknown', 'n/a', 'generic']],
    ]],
];

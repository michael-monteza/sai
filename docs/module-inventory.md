| Method | Route | Handler | Guard | Permission | Module today |
|---|---|---|---|---|---|
| GET | `/console/assets/accounts/setting` | AccountsModule | permission | assets.identity.read | detail_accounts |
| POST | `/console/assets/accounts/setting` | AccountsModule | permission | assets.identity.read | detail_accounts |
| GET | `/console/assets/{id:\d+}/accounts` | AccountsModule | permission | assets.identity.read | detail_accounts |
| GET | `/console/access-review` | AdminModule | permission | users.read | core |
| GET | `/console/audit` | AdminModule | permission | audit.read | core |
| GET | `/console/audit/verify` | AdminModule | permission | audit.read | core |
| GET | `/console/company-export` | AdminModule | permission | users.write | core |
| GET | `/console/export/audit` | AdminModule | permission | audit.read | core |
| GET | `/console/me` | AdminModule | session only | - | - |
| POST | `/console/me/mfa/disable` | AdminModule | session only | - | - |
| POST | `/console/me/mfa/enable` | AdminModule | session only | - | - |
| POST | `/console/me/mfa/setup` | AdminModule | session only | - | - |
| POST | `/console/me/password` | AdminModule | session only | - | - |
| GET | `/console/me/security` | AdminModule | session only | - | - |
| POST | `/console/me/sessions/revoke-others` | AdminModule | session only | - | - |
| POST | `/console/me/sessions/{id:\d+}/revoke` | AdminModule | session only | - | - |
| GET | `/console/modules/matrix` | AdminModule | permission | users.read | core |
| GET | `/console/roles` | AdminModule | permission | users.read | core |
| POST | `/console/tenant/switch` | AdminModule | permission | tenants.read | core |
| GET | `/console/tenants` | AdminModule | permission | tenants.read | core |
| POST | `/console/tenants` | AdminModule | permission | tenants.write | core |
| POST | `/console/tenants/delete` | AdminModule | permission | tenants.delete | core |
| POST | `/console/tenants/{id:\d+}` | AdminModule | permission | tenants.write | core |
| GET | `/console/tenants/{id:\d+}/licence` | AdminModule | permission | tenants.read | core |
| POST | `/console/tenants/{id:\d+}/licence` | AdminModule | permission | tenants.write | core |
| POST | `/console/tenants/{id:\d+}/licence/remove` | AdminModule | permission | tenants.write | core |
| GET | `/console/tenants/{id:\d+}/modules` | AdminModule | permission | tenants.read | core |
| POST | `/console/tenants/{id:\d+}/modules` | AdminModule | permission | tenants.write | core |
| GET | `/console/trial` | AdminModule | permission | users.read | core |
| GET | `/console/users` | AdminModule | permission | users.read | core |
| POST | `/console/users` | AdminModule | permission | users.write | core |
| POST | `/console/users/delete` | AdminModule | permission | users.delete | core |
| POST | `/console/users/{id:\d+}` | AdminModule | permission | users.write | core |
| POST | `/console/users/{id:\d+}/mfa-reset` | AdminModule | permission | users.write | core |
| GET | `/console/adoption` | AnalyticsModule | permission | adoption.read | ai_shadow |
| POST | `/console/adoption/settings` | AnalyticsModule | permission | adoption.write | ai_shadow |
| GET | `/console/dashboard` | AnalyticsModule | permission | dashboard.read | core |
| GET | `/console/dashboard/summary` | AnalyticsModule | permission | reports.read | reports_plus |
| GET | `/console/export/adoption` | AnalyticsModule | permission | adoption.read | ai_shadow |
| GET | `/console/reports` | AnalyticsModule | permission | reports.read | reports_plus |
| GET | `/console/reports/{name:[a-z-]+}` | AnalyticsModule | permission | reports.read | reports_plus |
| GET | `/console/retention` | AnalyticsModule | permission | reports.read | reports_plus |
| POST | `/console/retention` | AnalyticsModule | permission | retention.write | core |
| GET | `/console/assets/import` | AssetImportModule | permission | assets.import | asset_management |
| POST | `/console/assets/import` | AssetImportModule | permission | assets.import | asset_management |
| GET | `/console/assets/import/template` | AssetImportModule | permission | assets.import | asset_management |
| POST | `/console/assets/import/{id:\d+}/cancel` | AssetImportModule | permission | assets.import | asset_management |
| POST | `/console/assets/import/{id:\d+}/confirm` | AssetImportModule | permission | assets.import | asset_management |
| POST | `/console/assets/import/{id:\d+}/undo` | AssetImportModule | permission | assets.import | asset_management |
| POST | `/console/assets/inventory/upload` | AssetInventoryModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/inventory` | AssetInventoryModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}/scan-now` | AssetInventoryModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/attachments` | AssetRecordModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}/attachments` | AssetRecordModule | permission | assets.write | asset_discovery, asset_management |
| DELETE | `/console/assets/{id:\d+}/attachments/{aid:\d+}` | AssetRecordModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/history` | AssetRecordModule | permission | audit.read | core |
| GET | `/console/assets/{id:\d+}/relationships` | AssetRecordModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}/relationships` | AssetRecordModule | permission | assets.write | asset_discovery, asset_management |
| DELETE | `/console/assets/{id:\d+}/relationships/{rid:\d+}` | AssetRecordModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets` | AssetsModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/bulk` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/summary` | AssetsModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/assets/type-rules` | AssetsModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/type-rules` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/type-rules/{id:\d+}/delete` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/type-rules/{id:\d+}/toggle` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/types` | AssetsModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/types/detect` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}/link` | AssetsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/deviations` | BaselineModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/baseline` | BaselineModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/{id:\d+}/baseline` | BaselineModule | permission | assets.baseline.write | asset_management |
| POST | `/console/assets/{id:\d+}/baseline/capture` | BaselineModule | permission | assets.baseline.write | asset_management |
| POST | `/console/assets/{id:\d+}/licensed` | BaselineModule | permission | assets.baseline.write | asset_management |
| POST | `/console/assets/{id:\d+}/licensed/{lid:\d+}/remove` | BaselineModule | permission | assets.baseline.write | asset_management |
| GET | `/console/assets/{id:\d+}/bservices` | BusinessServicesModule | permission | services.read | business_services, detail_services |
| GET | `/console/bservices` | BusinessServicesModule | permission | services.read | business_services, detail_services |
| POST | `/console/bservices` | BusinessServicesModule | permission | services.write | business_services, detail_services |
| POST | `/console/bservices/bindings/{id:\d+}/delete` | BusinessServicesModule | permission | services.write | business_services, detail_services |
| GET | `/console/bservices/export` | BusinessServicesModule | permission | services.read | business_services, detail_services |
| GET | `/console/bservices/impact` | BusinessServicesModule | permission | services.read | business_services, detail_services |
| POST | `/console/bservices/map-suggestions` | BusinessServicesModule | permission | services.write | business_services, detail_services |
| GET | `/console/bservices/{id:\d+}` | BusinessServicesModule | permission | services.read | business_services, detail_services |
| POST | `/console/bservices/{id:\d+}` | BusinessServicesModule | permission | services.write | business_services, detail_services |
| POST | `/console/bservices/{id:\d+}/bindings` | BusinessServicesModule | permission | services.write | business_services, detail_services |
| POST | `/console/bservices/{id:\d+}/delete` | BusinessServicesModule | permission | services.delete | business_services, detail_services |
| GET | `/collector/config` | CollectorApiModule | collector key | - | - |
| GET | `/collector/domains` | CollectorApiModule | collector key | - | - |
| POST | `/collector/heartbeat` | CollectorApiModule | collector key | - | - |
| POST | `/collector/inventory` | CollectorApiModule | collector key | - | - |
| POST | `/collector/register` | CollectorApiModule | public | - | - |
| POST | `/events/ingest` | CollectorApiModule | collector key | - | - |
| POST | `/inventory/upload` | CollectorApiModule | public | - | - |
| GET | `/console/compliance` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/compliance/summary` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/compliance/{fw:[a-z0-9-]+}` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/compliance/{fw:[a-z0-9-]+}/{ref}` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/export/compliance` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/export/incidents` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/export/privacy` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/export/risks` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/export/snapshot/{id:\d+}` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/incidents` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/incidents` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/incidents/report` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/incidents/{id:\d+}` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/incidents/{id:\d+}` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/incidents/{id:\d+}/notes` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/privacy` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/privacy/company` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/privacy/processors` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/privacy/processors/{id:\d+}` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/privacy/processors/{id:\d+}/delete` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/privacy/services/{id:\d+}` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/risks` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/risks` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/risks/method` | ComplianceModule | permission | compliance.write | compliance |
| POST | `/console/risks/{id:\d+}` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/snapshots` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/snapshots` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/snapshots/{id:\d+}` | ComplianceModule | permission | compliance.read | compliance |
| GET | `/console/snapshots/{id:\d+}/compare` | ComplianceModule | permission | compliance.read | compliance |
| POST | `/console/snapshots/{id:\d+}/signoff` | ComplianceModule | permission | compliance.write | compliance |
| GET | `/console/assets/{id:\d+}/connections` | DependencyModule | permission | assets.security.read | detail_security |
| GET | `/console/assets/{id:\d+}/dependencies` | DependencyModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/impact` | DependencyModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/discovery` | DiscoveryModule | permission | discovery.read | ai_shadow |
| POST | `/console/discovery/delete` | DiscoveryModule | permission | discovery.delete | ai_shadow |
| POST | `/console/discovery/{id:\d+}` | DiscoveryModule | permission | discovery.write | ai_shadow |
| GET | `/console/discovery/{id:\d+}/hosts` | DiscoveryModule | permission | discovery.read | ai_shadow |
| GET | `/console/downloads` | DownloadsModule | permission | collectors.read | core |
| POST | `/console/downloads/ready` | DownloadsModule | permission | integrations.write | integrations |
| GET | `/console/downloads/{tool:[a-z]+}` | DownloadsModule | permission | collectors.read | core |
| GET | `/console/eol` | EolModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/eol/entries` | EolModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/eol/entries` | EolModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/eol/entries/{id:\d+}/delete` | EolModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/activity` | FleetModule | permission | workstations.read | asset_discovery |
| GET | `/console/collector-package` | FleetModule | permission | collectors.read | core |
| GET | `/console/collectors` | FleetModule | permission | collectors.read | core |
| POST | `/console/collectors/delete` | FleetModule | permission | collectors.delete | core |
| POST | `/console/collectors/{id:\d+}` | FleetModule | permission | collectors.write | core |
| POST | `/console/enrollment/builds/revoke` | FleetModule | permission | collectors.write | core |
| GET | `/console/enrollment/enrolled` | FleetModule | permission | collectors.read | core |
| POST | `/console/enrollment/regenerate` | FleetModule | permission | collectors.write | core |
| GET | `/console/enrollment/settings` | FleetModule | permission | collectors.read | core |
| POST | `/console/enrollment/settings` | FleetModule | permission | collectors.write | core |
| GET | `/console/enrollment/tokens` | FleetModule | permission | collectors.read | core |
| POST | `/console/enrollment/tokens` | FleetModule | permission | collectors.write | core |
| POST | `/console/enrollment/tokens/{id:\d+}/revoke` | FleetModule | permission | collectors.write | core |
| GET | `/console/services/{id:\d+}/workstations` | FleetModule | permission | inventory.read | ai_shadow |
| GET | `/console/workstations` | FleetModule | permission | workstations.read | asset_discovery |
| GET | `/console/workstations/history` | FleetModule | permission | workstations.read | asset_discovery |
| POST | `/console/workstations/map` | FleetModule | permission | workstations.write | asset_discovery |
| POST | `/console/workstations/unmap` | FleetModule | permission | workstations.write | asset_discovery |
| GET | `/console/export/iso` | GovernanceModule | permission | iso.read | ai_governance |
| GET | `/console/iso` | GovernanceModule | permission | iso.read | ai_governance |
| POST | `/console/iso/controls/{id:\d+}` | GovernanceModule | permission | iso.write | ai_governance |
| GET | `/console/policies` | GovernanceModule | permission | governance.read | ai_governance |
| POST | `/console/policies` | GovernanceModule | permission | governance.write | ai_governance |
| POST | `/console/policies/delete` | GovernanceModule | permission | governance.delete | ai_governance |
| POST | `/console/policies/{id:\d+}` | GovernanceModule | permission | governance.write | ai_governance |
| GET | `/console/requests` | GovernanceModule | permission | governance.read | ai_governance |
| POST | `/console/requests` | GovernanceModule | permission | governance.write | ai_governance |
| POST | `/console/requests/delete` | GovernanceModule | permission | governance.delete | ai_governance |
| POST | `/console/requests/{id:\d+}` | GovernanceModule | permission | governance.write | ai_governance |
| POST | `/console/requests/{id:\d+}/decide` | GovernanceModule | permission | governance.write | ai_governance |
| GET | `/console/hardware/audits` | HardwareModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/hardware/audits` | HardwareModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/hardware/audits/{id:\d+}` | HardwareModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/hardware/audits/{id:\d+}/check` | HardwareModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/hardware/audits/{id:\d+}/close` | HardwareModule | permission | assets.lifecycle | asset_lifecycle |
| GET | `/console/hardware/disposals` | HardwareModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/hardware/disposals` | HardwareModule | permission | assets.lifecycle | asset_lifecycle |
| GET | `/console/hardware/leases` | HardwareModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/hardware/stock` | HardwareModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/hardware/stock/levels` | HardwareModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/integration-tokens` | IntegrationsModule | permission | integrations.write | integrations |
| POST | `/console/integration-tokens/delete` | IntegrationsModule | permission | integrations.delete | integrations |
| POST | `/console/integration-tokens/{id:\d+}/rotate` | IntegrationsModule | permission | integrations.write | integrations |
| GET | `/console/integrations` | IntegrationsModule | permission | integrations.read | integrations |
| POST | `/console/integrations` | IntegrationsModule | permission | integrations.write | integrations |
| POST | `/console/integrations/delete` | IntegrationsModule | permission | integrations.delete | integrations |
| POST | `/console/integrations/{id:\d+}` | IntegrationsModule | permission | integrations.write | integrations |
| GET | `/console/integrations/{id:\d+}/deliveries` | IntegrationsModule | permission | integrations.read | integrations |
| POST | `/console/integrations/{id:\d+}/run` | IntegrationsModule | permission | integrations.write | integrations |
| POST | `/console/integrations/{id:\d+}/test` | IntegrationsModule | permission | integrations.write | integrations |
| GET | `/console/export/inventory` | InventoryModule | permission | inventory.read | ai_shadow |
| POST | `/console/risk/recalculate` | InventoryModule | permission | inventory.write | ai_shadow |
| GET | `/console/services` | InventoryModule | permission | inventory.read | ai_shadow |
| POST | `/console/services` | InventoryModule | permission | inventory.write | ai_shadow |
| POST | `/console/services/delete` | InventoryModule | permission | inventory.delete | ai_shadow |
| POST | `/console/services/{id:\d+}` | InventoryModule | permission | inventory.write | ai_shadow |
| GET | `/console/ipam` | IpamModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/ipam/reservations/{id:\d+}/delete` | IpamModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/ipam/subnets` | IpamModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/ipam/subnets/{id:\d+}` | IpamModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/ipam/subnets/{id:\d+}` | IpamModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/ipam/subnets/{id:\d+}/delete` | IpamModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/ipam/subnets/{id:\d+}/reserve` | IpamModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/lifecycle` | LifecycleModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/lifecycle` | LifecycleModule | permission | assets.lifecycle | asset_lifecycle |
| GET | `/console/assets/lifecycle/{id:\d+}` | LifecycleModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/lifecycle/{id:\d+}/cancel` | LifecycleModule | permission | assets.lifecycle | asset_lifecycle |
| GET | `/console/assets/lifecycle/{id:\d+}/pdf` | LifecycleModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/locations` | LocationsModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/locations/import-text` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/racks` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/locations/racks/{id:\d+}` | LocationsModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/locations/racks/{id:\d+}` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/racks/{id:\d+}/delete` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/racks/{id:\d+}/place` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/racks/{id:\d+}/remove` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/rooms` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/rooms/{id:\d+}` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/rooms/{id:\d+}/assign` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/rooms/{id:\d+}/delete` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/sites` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/sites/{id:\d+}` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/locations/sites/{id:\d+}/delete` | LocationsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/map` | MapModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/map/network` | MapModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/map/sites/{id:\d+}/place` | MapModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/monitor` | MonitorModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/monitor/alerts/{id:\d+}/acknowledge` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/alerts/{id:\d+}/resolve` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/defaults` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/rules` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/rules/{id:\d+}` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/rules/{id:\d+}/delete` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/monitor/run` | MonitorModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/network/hosts` | NetworkDiscoveryModule | permission | assets.network.scan | network_mapping |
| GET | `/console/assets/network/scopes` | NetworkDiscoveryModule | permission | assets.network.scan | network_mapping |
| POST | `/console/assets/network/scopes` | NetworkDiscoveryModule | permission | assets.network.scan | network_mapping |
| DELETE | `/console/assets/network/scopes/{id:\d+}` | NetworkDiscoveryModule | permission | assets.network.scan | network_mapping |
| POST | `/console/assets/network/scopes/{id:\d+}` | NetworkDiscoveryModule | permission | assets.network.scan | network_mapping |
| POST | `/network/results` | NetworkDiscoveryModule | public | - | - |
| GET | `/network/scopes` | NetworkDiscoveryModule | public | - | - |
| GET | `/` | PagesModule | public | - | - |
| GET | `/auth/google` | PagesModule | public | - | - |
| GET | `/auth/google/callback` | PagesModule | public | - | - |
| GET | `/index.php` | PagesModule | public | - | - |
| GET | `/login` | PagesModule | public | - | - |
| POST | `/login` | PagesModule | public | - | - |
| GET | `/login.php` | PagesModule | public | - | - |
| POST | `/login.php` | PagesModule | public | - | - |
| POST | `/logout` | PagesModule | public | - | - |
| GET | `/console/assets/contracts` | ProcurementModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/contracts` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| DELETE | `/console/assets/contracts/{id:\d+}` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/contracts/{id:\d+}` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/contracts/{id:\d+}/assets` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/suppliers` | ProcurementModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/assets/suppliers` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| DELETE | `/console/assets/suppliers/{id:\d+}` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/suppliers/{id:\d+}` | ProcurementModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/{id:\d+}/financial` | ProcurementModule | permission | assets.financial.read | asset_lifecycle |
| POST | `/console/assets/{id:\d+}/financial` | ProcurementModule | permission | assets.financial.read | asset_lifecycle |
| GET | `/console/purchasing/orders` | PurchasingModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/purchasing/orders` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/purchasing/orders/{id:\d+}` | PurchasingModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/purchasing/orders/{id:\d+}/cancel` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/purchasing/orders/{id:\d+}/place` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/purchasing/orders/{id:\d+}/receive` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/purchasing/requests` | PurchasingModule | permission | assets.read | asset_discovery, asset_management |
| POST | `/console/purchasing/requests` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/purchasing/requests/{id:\d+}/cancel` | PurchasingModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/purchasing/requests/{id:\d+}/decide` | PurchasingModule | permission | assets.lifecycle | asset_lifecycle |
| GET | `/console/ip-map` | RegistryModule | permission | registry.read | ai_shadow |
| POST | `/console/ip-map/refresh` | RegistryModule | permission | monitoring.write | core |
| GET | `/console/monitoring` | RegistryModule | permission | registry.read | ai_shadow |
| POST | `/console/monitoring` | RegistryModule | permission | monitoring.write | core |
| GET | `/console/registry` | RegistryModule | permission | registry.read | ai_shadow |
| GET | `/console/registry/domains` | RegistryModule | permission | registry.read | ai_shadow |
| POST | `/console/registry/domains` | RegistryModule | permission | registry.write | ai_shadow |
| POST | `/console/registry/domains/delete` | RegistryModule | permission | registry.delete | ai_shadow |
| POST | `/console/registry/domains/{id:\d+}` | RegistryModule | permission | registry.write | ai_shadow |
| GET | `/console/registry/history` | RegistryModule | permission | registry.read | ai_shadow |
| POST | `/console/registry/import` | RegistryModule | permission | registry.write | ai_shadow |
| POST | `/console/assets/contracts/{id:\d+}/renew` | RenewalsModule | permission | assets.write | asset_discovery, asset_management |
| POST | `/console/assets/contracts/{id:\d+}/status` | RenewalsModule | permission | assets.write | asset_discovery, asset_management |
| GET | `/console/assets/renewals` | RenewalsModule | permission | assets.read | asset_discovery, asset_management |
| GET | `/console/builder` | ReportBuilderModule | permission | reports.read | reports_plus |
| GET | `/console/builder/board` | ReportBuilderModule | permission | reports.read | reports_plus |
| POST | `/console/builder/reports` | ReportBuilderModule | permission | reports.write | reports_plus |
| POST | `/console/builder/reports/{id:\d+}` | ReportBuilderModule | permission | reports.write | reports_plus |
| POST | `/console/builder/reports/{id:\d+}/delete` | ReportBuilderModule | permission | reports.write | reports_plus |
| GET | `/console/builder/reports/{id:\d+}/run` | ReportBuilderModule | permission | reports.read | reports_plus |
| POST | `/console/builder/tiles` | ReportBuilderModule | permission | reports.write | reports_plus |
| POST | `/console/builder/tiles/{id:\d+}/delete` | ReportBuilderModule | permission | reports.write | reports_plus |
| POST | `/console/builder/tiles/{id:\d+}/move` | ReportBuilderModule | permission | reports.write | reports_plus |
| GET | `/console/security/patches` | SecurityModule | permission | security.read | detail_security |
| GET | `/console/security/posture` | SecurityModule | permission | security.read | detail_security |
| POST | `/console/services/detect` | ServicesModule | permission | services.write | business_services, detail_services |
| GET | `/console/services/rules` | ServicesModule | permission | services.read | business_services, detail_services |
| GET | `/console/services/setting` | ServicesModule | permission | services.read | business_services, detail_services |
| POST | `/console/services/setting` | ServicesModule | permission | services.write | business_services, detail_services |
| GET | `/console/services/suggestions` | ServicesModule | permission | services.read | business_services, detail_services |
| POST | `/console/services/suggestions/bulk` | ServicesModule | permission | services.write | business_services, detail_services |
| GET | `/console/settings/auth` | SettingsModule | permission | settings.auth | core |
| POST | `/console/settings/auth` | SettingsModule | permission | settings.auth | core |
| POST | `/console/settings/auth/test` | SettingsModule | permission | settings.auth | core |
| GET | `/siem/events` | SiemModule | public | - | - |
| GET | `/siem/usage` | SiemModule | public | - | - |
| GET | `/console/snmp` | SnmpModule | permission | assets.network.scan | network_mapping |
| POST | `/console/snmp/targets` | SnmpModule | permission | assets.network.scan | network_mapping |
| POST | `/console/snmp/targets/{id:\d+}` | SnmpModule | permission | assets.network.scan | network_mapping |
| POST | `/console/snmp/targets/{id:\d+}/delete` | SnmpModule | permission | assets.network.scan | network_mapping |
| POST | `/console/snmp/targets/{id:\d+}/run` | SnmpModule | permission | assets.network.scan | network_mapping |
| GET | `/console/sysmon` | SysmonModule | permission | collectors.read | core |
| GET | `/console/vcenter` | VcenterModule | permission | assets.network.scan | network_mapping |
| POST | `/console/vcenter/targets` | VcenterModule | permission | assets.network.scan | network_mapping |
| POST | `/console/vcenter/targets/{id:\d+}` | VcenterModule | permission | assets.network.scan | network_mapping |
| POST | `/console/vcenter/targets/{id:\d+}/delete` | VcenterModule | permission | assets.network.scan | network_mapping |
| POST | `/console/vcenter/targets/{id:\d+}/run` | VcenterModule | permission | assets.network.scan | network_mapping |
| GET | `/logout` | closure | public | - | - |

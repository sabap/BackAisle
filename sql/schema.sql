-- BackAisle SQL Server schema (setup wizard). Safe to re-run.
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'users')
CREATE TABLE users (
  id INT IDENTITY(1,1) PRIMARY KEY,
  username NVARCHAR(128) NOT NULL UNIQUE,
  password_hash NVARCHAR(255) NOT NULL,
  role NVARCHAR(16) NOT NULL,
  source NVARCHAR(32) NOT NULL DEFAULT 'local',
  display_name NVARCHAR(255) NULL,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'devices')
CREATE TABLE devices (
  id INT IDENTITY(1,1) PRIMARY KEY,
  ip NVARCHAR(64) NOT NULL,
  hostname NVARCHAR(255) NULL,
  mac NVARCHAR(64) NULL,
  model NVARCHAR(128) NULL,
  serial NVARCHAR(128) NULL,
  firmware NVARCHAR(64) NULL,
  snmp_name NVARCHAR(128) NULL,
  site NVARCHAR(128) NULL,
  building NVARCHAR(128) NULL,
  idf_closet NVARCHAR(128) NULL,
  rack NVARCHAR(128) NULL,
  circuit NVARCHAR(128) NULL,
  load_notes NVARCHAR(MAX) NULL,
  install_date NVARCHAR(32) NULL,
  last_battery_replacement NVARCHAR(32) NULL,
  warranty_replace_by NVARCHAR(32) NULL,
  sensor_expected INT NOT NULL DEFAULT 1,
  sensor_present INT NULL,
  is_simulated INT NOT NULL DEFAULT 0,
  enabled INT NOT NULL DEFAULT 1,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  updated_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  group_id INT NULL,
  snmp_profile_id INT NULL,
  va_rating FLOAT NULL,
  kind NVARCHAR(32) NOT NULL DEFAULT 'ups',
  rack_id INT NULL,
  position_u INT NULL,
  u_height INT NOT NULL DEFAULT 1,
  face NVARCHAR(16) NOT NULL DEFAULT 'both',
  port_count INT NULL,
  manufacturer NVARCHAR(128) NULL,
  template_id INT NULL,
  web_credential_id INT NULL,
  on_floor INT NOT NULL DEFAULT 0,
  agent_firmware NVARCHAR(64) NULL
);
GO
IF COL_LENGTH('devices', 'web_credential_id') IS NULL
  ALTER TABLE devices ADD web_credential_id INT NULL;
GO
IF COL_LENGTH('devices', 'purchased_from') IS NULL
  ALTER TABLE devices ADD purchased_from NVARCHAR(128) NULL;
GO
IF COL_LENGTH('devices', 'warranty_vendor') IS NULL
  ALTER TABLE devices ADD warranty_vendor NVARCHAR(128) NULL;
GO
IF COL_LENGTH('devices', 'warranty_expires') IS NULL
  ALTER TABLE devices ADD warranty_expires NVARCHAR(32) NULL;
GO
IF COL_LENGTH('devices', 'device_picture') IS NULL
  ALTER TABLE devices ADD device_picture NVARCHAR(255) NULL;
GO
IF COL_LENGTH('devices', 'on_floor') IS NULL
  ALTER TABLE devices ADD on_floor INT NOT NULL CONSTRAINT DF_devices_on_floor DEFAULT 0;
GO
IF COL_LENGTH('devices', 'agent_firmware') IS NULL
  ALTER TABLE devices ADD agent_firmware NVARCHAR(64) NULL;
GO
IF COL_LENGTH('devices', 'invoice_number') IS NULL
  ALTER TABLE devices ADD invoice_number NVARCHAR(64) NULL;
GO
IF COL_LENGTH('devices', 'po_number') IS NULL
  ALTER TABLE devices ADD po_number NVARCHAR(64) NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'vendor_integrations')
CREATE TABLE vendor_integrations (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(128) NOT NULL,
  provider NVARCHAR(32) NOT NULL,
  environment NVARCHAR(16) NOT NULL,
  username NVARCHAR(255) NOT NULL,
  client_id NVARCHAR(128) NULL,
  assets_criteria NVARCHAR(4000) NULL,
  expirations_criteria NVARCHAR(4000) NULL,
  last_sync NVARCHAR(32) NULL,
  last_error NVARCHAR(400) NULL,
  last_assets INT NULL,
  last_matched INT NULL,
  last_warranties INT NULL,
  created_at NVARCHAR(32) NULL,
  updated_at NVARCHAR(32) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'poll_state')
CREATE TABLE poll_state (
  device_id INT NOT NULL PRIMARY KEY,
  last_success NVARCHAR(32) NULL,
  last_attempt NVARCHAR(32) NULL,
  last_trap NVARCHAR(32) NULL,
  consecutive_failures INT NOT NULL DEFAULT 0,
  last_error NVARCHAR(MAX) NULL,
  comm_state NVARCHAR(32) NOT NULL DEFAULT 'unknown'
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'samples')
CREATE TABLE samples (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  ts NVARCHAR(32) NOT NULL,
  output_status INT NULL,
  battery_status INT NULL,
  capacity_pct FLOAT NULL,
  runtime_min FLOAT NULL,
  load_pct FLOAT NULL,
  input_voltage FLOAT NULL,
  output_voltage FLOAT NULL,
  temp_f FLOAT NULL,
  humidity_pct FLOAT NULL,
  on_battery INT NULL,
  sensor_present INT NULL,
  replace_battery INT NULL,
  power_w FLOAT NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'ix_samples_dev_ts')
CREATE INDEX ix_samples_dev_ts ON samples(device_id, ts);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_samples_climate' AND object_id = OBJECT_ID(N'samples'))
CREATE INDEX ix_samples_climate ON samples(device_id, ts) WHERE temp_f IS NOT NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'samples_hourly')
CREATE TABLE samples_hourly (
  device_id INT NOT NULL,
  hour_ts NVARCHAR(32) NOT NULL,
  capacity_avg FLOAT NULL,
  runtime_avg FLOAT NULL,
  load_avg FLOAT NULL,
  input_voltage_avg FLOAT NULL,
  temp_f_avg FLOAT NULL,
  humidity_avg FLOAT NULL,
  power_avg FLOAT NULL,
  PRIMARY KEY (device_id, hour_ts)
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'events')
CREATE TABLE events (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NULL,
  ts DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  severity NVARCHAR(16) NOT NULL,
  code NVARCHAR(64) NOT NULL,
  message NVARCHAR(MAX) NOT NULL,
  details NVARCHAR(MAX) NULL,
  source NVARCHAR(16) NULL
);
GO
IF COL_LENGTH('events', 'source') IS NULL
ALTER TABLE events ADD source NVARCHAR(16) NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'ix_events_ts')
CREATE INDEX ix_events_ts ON events(ts);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'thresholds')
CREATE TABLE thresholds (
  id INT IDENTITY(1,1) PRIMARY KEY,
  scope NVARCHAR(32) NOT NULL,
  site NVARCHAR(128) NULL,
  idf_closet NVARCHAR(128) NULL,
  device_id INT NULL,
  on_battery_minutes INT NOT NULL DEFAULT 5,
  capacity_low INT NOT NULL DEFAULT 30,
  runtime_low_min INT NOT NULL DEFAULT 15,
  temp_high_f FLOAT NOT NULL DEFAULT 85,
  temp_low_f FLOAT NOT NULL DEFAULT 50,
  humidity_high INT NOT NULL DEFAULT 70,
  humidity_low INT NOT NULL DEFAULT 20,
  poll_fail_count INT NOT NULL DEFAULT 3
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'alerts')
CREATE TABLE alerts (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  code NVARCHAR(64) NOT NULL,
  severity NVARCHAR(16) NOT NULL,
  status NVARCHAR(16) NOT NULL,
  message NVARCHAR(MAX) NOT NULL,
  opened_at NVARCHAR(32) NOT NULL,
  acked_at NVARCHAR(32) NULL,
  cleared_at NVARCHAR(32) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'audit_log')
CREATE TABLE audit_log (
  id INT IDENTITY(1,1) PRIMARY KEY,
  ts DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  username NVARCHAR(128) NULL,
  action NVARCHAR(64) NOT NULL,
  entity NVARCHAR(64) NULL,
  entity_id NVARCHAR(64) NULL,
  details NVARCHAR(MAX) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'groups')
CREATE TABLE groups (
  id INT IDENTITY(1,1) PRIMARY KEY,
  parent_id INT NULL,
  name NVARCHAR(255) NOT NULL,
  alert_hold_sec INT NOT NULL DEFAULT 180,
  notes NVARCHAR(MAX) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'racks')
CREATE TABLE racks (
  id INT IDENTITY(1,1) PRIMARY KEY,
  group_id INT NOT NULL,
  name NVARCHAR(128) NOT NULL,
  u_height INT NOT NULL DEFAULT 42,
  sort_order INT NOT NULL DEFAULT 0,
  notes NVARCHAR(MAX) NULL,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  updated_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'device_templates')
CREATE TABLE device_templates (
  id INT IDENTITY(1,1) PRIMARY KEY,
  manufacturer NVARCHAR(128) NULL,
  model NVARCHAR(128) NOT NULL,
  kind NVARCHAR(32) NOT NULL DEFAULT 'other',
  u_height INT NOT NULL DEFAULT 1,
  face NVARCHAR(16) NOT NULL DEFAULT 'both',
  port_count INT NULL,
  va_rating FLOAT NULL,
  watts FLOAT NULL,
  weight_kg FLOAT NULL,
  notes NVARCHAR(MAX) NULL,
  snmp_profile_id INT NULL,
  front_picture NVARCHAR(255) NULL,
  rear_picture NVARCHAR(255) NULL,
  mount_form NVARCHAR(16) NOT NULL DEFAULT 'rackmount',
  is_active INT NOT NULL DEFAULT 1,
  plug_type NVARCHAR(32) NULL,
  outlet_count INT NULL,
  data_port_count INT NULL,
  env_port_count INT NULL,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  updated_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF COL_LENGTH('device_templates', 'mount_form') IS NULL
  ALTER TABLE device_templates ADD mount_form NVARCHAR(16) NOT NULL CONSTRAINT DF_tpl_mount_form DEFAULT 'rackmount';
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'device_template_outlets')
CREATE TABLE device_template_outlets (
  template_id INT NOT NULL,
  port_no INT NOT NULL,
  plug_type NVARCHAR(32) NULL,
  label NVARCHAR(128) NULL,
  PRIMARY KEY (template_id, port_no)
);
GO
IF COL_LENGTH('device_templates', 'layout_json') IS NULL
  ALTER TABLE device_templates ADD layout_json NVARCHAR(MAX) NULL;
GO
IF COL_LENGTH('device_templates', 'port_type') IS NULL
  ALTER TABLE device_templates ADD port_type NVARCHAR(64) NULL;
GO
IF COL_LENGTH('device_templates', 'port_speed') IS NULL
  ALTER TABLE device_templates ADD port_speed NVARCHAR(64) NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'part_templates')
CREATE TABLE part_templates (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(128) NOT NULL,
  vendor NVARCHAR(128) NULL,
  model NVARCHAR(128) NULL,
  part_kind NVARCHAR(32) NOT NULL,
  weight_kg FLOAT NULL,
  picture NVARCHAR(255) NULL,
  port_count INT NULL,
  port_type NVARCHAR(64) NULL,
  port_speed NVARCHAR(64) NULL,
  mgmt_port_count INT NULL,
  input_count INT NULL,
  plug_type NVARCHAR(32) NULL,
  input_voltage NVARCHAR(32) NULL,
  watts FLOAT NULL,
  notes NVARCHAR(MAX) NULL,
  is_active INT NOT NULL DEFAULT 1,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  updated_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'device_parts')
CREATE TABLE device_parts (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  part_template_id INT NULL,
  part_kind NVARCHAR(32) NOT NULL,
  slot_key NVARCHAR(32) NOT NULL,
  serial NVARCHAR(128) NULL,
  purchased_from NVARCHAR(128) NULL,
  install_date NVARCHAR(32) NULL,
  warranty_vendor NVARCHAR(128) NULL,
  warranty_expires NVARCHAR(32) NULL,
  weight_kg FLOAT NULL,
  port_count INT NULL,
  port_type NVARCHAR(64) NULL,
  port_speed NVARCHAR(64) NULL,
  mgmt_port_count INT NULL,
  input_count INT NULL,
  plug_type NVARCHAR(32) NULL,
  input_voltage NVARCHAR(32) NULL,
  watts FLOAT NULL,
  feed_label NVARCHAR(200) NULL,
  link_label NVARCHAR(200) NULL,
  stack_label NVARCHAR(200) NULL,
  notes NVARCHAR(MAX) NULL,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  updated_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'ux_device_parts_slot' AND object_id = OBJECT_ID('device_parts'))
  CREATE UNIQUE INDEX ux_device_parts_slot ON device_parts(device_id, slot_key);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'template_parts')
CREATE TABLE template_parts (
  id INT IDENTITY(1,1) PRIMARY KEY,
  template_id INT NOT NULL,
  part_template_id INT NOT NULL,
  slot_key NVARCHAR(32) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0
);
GO
IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'ux_template_parts_slot' AND object_id = OBJECT_ID('template_parts'))
  CREATE UNIQUE INDEX ux_template_parts_slot ON template_parts(template_id, slot_key);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'snmp_profiles')
CREATE TABLE snmp_profiles (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(128) NOT NULL,
  username NVARCHAR(128) NOT NULL,
  auth_proto NVARCHAR(16) NOT NULL DEFAULT 'SHA',
  priv_proto NVARCHAR(16) NOT NULL DEFAULT 'AES',
  cred_style NVARCHAR(16) NOT NULL DEFAULT 'authpriv',
  web_user NVARCHAR(128) NULL,
  is_default INT NOT NULL DEFAULT 0,
  notes NVARCHAR(MAX) NULL
);
GO
IF COL_LENGTH('snmp_profiles', 'cred_style') IS NULL
  ALTER TABLE snmp_profiles ADD cred_style NVARCHAR(16) NOT NULL CONSTRAINT DF_snmp_profiles_cred_style DEFAULT 'authpriv';
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'web_credentials')
CREATE TABLE web_credentials (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(128) NOT NULL,
  username NVARCHAR(128) NOT NULL,
  notes NVARCHAR(MAX) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'settings')
CREATE TABLE settings (
  k NVARCHAR(128) NOT NULL PRIMARY KEY,
  v NVARCHAR(MAX) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'ldap_role_maps')
CREATE TABLE ldap_role_maps (
  id INT IDENTITY(1,1) PRIMARY KEY,
  group_token NVARCHAR(512) NOT NULL,
  role NVARCHAR(16) NOT NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'pending_alerts')
CREATE TABLE pending_alerts (
  device_id INT NOT NULL,
  code NVARCHAR(64) NOT NULL,
  first_seen NVARCHAR(32) NOT NULL,
  mailed_at NVARCHAR(32) NULL,
  PRIMARY KEY (device_id, code)
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'group_alerts')
CREATE TABLE group_alerts (
  id INT IDENTITY(1,1) PRIMARY KEY,
  group_id INT NOT NULL,
  code NVARCHAR(64) NOT NULL,
  status NVARCHAR(16) NOT NULL,
  message NVARCHAR(MAX) NULL,
  opened_at NVARCHAR(32) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'config_templates')
CREATE TABLE config_templates (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(128) NOT NULL,
  source_device_id INT NULL,
  source_ip NVARCHAR(64) NULL,
  path NVARCHAR(512) NOT NULL,
  pulled_at NVARCHAR(32) NOT NULL,
  notes NVARCHAR(MAX) NULL,
  is_default INT NOT NULL DEFAULT 0
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'firmware_images')
CREATE TABLE firmware_images (
  id INT IDENTITY(1,1) PRIMARY KEY,
  version NVARCHAR(64) NOT NULL,
  fw_path NVARCHAR(512) NOT NULL,
  data_path NVARCHAR(512) NOT NULL,
  notes_path NVARCHAR(512) NULL,
  source_name NVARCHAR(255) NULL,
  uploaded_at NVARCHAR(32) NOT NULL,
  uploaded_by NVARCHAR(128) NULL
);
GO
IF COL_LENGTH('firmware_images', 'notes_path') IS NULL
  ALTER TABLE firmware_images ADD notes_path NVARCHAR(512) NULL;
GO
IF COL_LENGTH('firmware_images', 'source_name') IS NULL
  ALTER TABLE firmware_images ADD source_name NVARCHAR(255) NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'power_vendors')
CREATE TABLE power_vendors (
  code NVARCHAR(32) NOT NULL PRIMARY KEY,
  name NVARCHAR(64) NOT NULL,
  apply_config INT NOT NULL DEFAULT 0,
  config_template_id INT NULL,
  enforce_firmware INT NOT NULL DEFAULT 0,
  firmware_id INT NULL,
  set_battery_date INT NOT NULL DEFAULT 0,
  updated_at NVARCHAR(32) NULL,
  updated_by NVARCHAR(128) NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM power_vendors WHERE code = 'cyberpower')
INSERT INTO power_vendors (code, name, apply_config, enforce_firmware, set_battery_date)
VALUES ('cyberpower', 'CyberPower', 0, 0, 0);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'write_jobs')
CREATE TABLE write_jobs (
  id INT IDENTITY(1,1) PRIMARY KEY,
  kind NVARCHAR(32) NOT NULL,
  status NVARCHAR(32) NOT NULL,
  simulate INT NOT NULL DEFAULT 0,
  stop_on_error INT NOT NULL DEFAULT 1,
  confirm_phrase NVARCHAR(64) NULL,
  created_by NVARCHAR(128) NULL,
  created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
  started_at NVARCHAR(32) NULL,
  ended_at NVARCHAR(32) NULL,
  template_id INT NULL,
  firmware_id INT NULL,
  payload_json NVARCHAR(MAX) NULL,
  error NVARCHAR(MAX) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'write_job_targets')
CREATE TABLE write_job_targets (
  id INT IDENTITY(1,1) PRIMARY KEY,
  job_id INT NOT NULL,
  device_id INT NOT NULL,
  ip NVARCHAR(64) NOT NULL,
  hostname NVARCHAR(255) NULL,
  status NVARCHAR(32) NOT NULL DEFAULT 'queued',
  step NVARCHAR(64) NULL,
  started_at NVARCHAR(32) NULL,
  ended_at NVARCHAR(32) NULL,
  error NVARCHAR(MAX) NULL,
  post_model NVARCHAR(128) NULL,
  post_firmware NVARCHAR(64) NULL,
  post_name NVARCHAR(128) NULL,
  post_location NVARCHAR(255) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'write_job_steps')
CREATE TABLE write_job_steps (
  id INT IDENTITY(1,1) PRIMARY KEY,
  target_id INT NOT NULL,
  seq INT NOT NULL,
  name NVARCHAR(64) NOT NULL,
  status NVARCHAR(32) NOT NULL,
  detail NVARCHAR(MAX) NULL,
  ts DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT 1 FROM thresholds WHERE scope = 'global')
INSERT INTO thresholds (scope, on_battery_minutes, capacity_low, runtime_low_min, temp_high_f, temp_low_f, humidity_high, humidity_low, poll_fail_count)
VALUES ('global', 5, 30, 15, 85, 50, 70, 20, 3);
GO
IF COL_LENGTH('users', 'email') IS NULL ALTER TABLE users ADD email NVARCHAR(255) NULL;
IF COL_LENGTH('users', 'department_id') IS NULL ALTER TABLE users ADD department_id INT NULL;
IF COL_LENGTH('users', 'role_id') IS NULL ALTER TABLE users ADD role_id INT NULL;
IF COL_LENGTH('users', 'is_active') IS NULL ALTER TABLE users ADD is_active INT NOT NULL CONSTRAINT DF_ba_users_active DEFAULT 1;
IF COL_LENGTH('devices', 'department_id') IS NULL ALTER TABLE devices ADD department_id INT NULL;
IF COL_LENGTH('devices', 'decommissioned_at') IS NULL ALTER TABLE devices ADD decommissioned_at NVARCHAR(32) NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'departments')
CREATE TABLE departments (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(150) NOT NULL,
  code NVARCHAR(32) NULL,
  manager_name NVARCHAR(150) NULL,
  contact_email NVARCHAR(255) NULL,
  contact_phone NVARCHAR(64) NULL,
  color_hex NVARCHAR(7) NOT NULL CONSTRAINT DF_ba_dept_color DEFAULT '#3b82f6',
  notes NVARCHAR(MAX) NULL,
  is_active INT NOT NULL CONSTRAINT DF_ba_dept_active DEFAULT 1,
  created_at DATETIME2 NOT NULL CONSTRAINT DF_ba_dept_created DEFAULT SYSUTCDATETIME()
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'roles')
CREATE TABLE roles (
  id INT IDENTITY(1,1) PRIMARY KEY,
  name NVARCHAR(64) NOT NULL UNIQUE,
  description NVARCHAR(500) NULL,
  permissions NVARCHAR(MAX) NOT NULL,
  is_system INT NOT NULL CONSTRAINT DF_ba_roles_system DEFAULT 1,
  code NVARCHAR(32) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'role_group_maps')
CREATE TABLE role_group_maps (
  id INT IDENTITY(1,1) PRIMARY KEY,
  role_id INT NOT NULL,
  auth_source NVARCHAR(20) NOT NULL,
  group_id NVARCHAR(512) NOT NULL,
  group_name NVARCHAR(255) NULL,
  notes NVARCHAR(255) NULL,
  is_active INT NOT NULL CONSTRAINT DF_ba_rgm_active DEFAULT 1
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'department_group_maps')
CREATE TABLE department_group_maps (
  id INT IDENTITY(1,1) PRIMARY KEY,
  department_id INT NOT NULL,
  auth_source NVARCHAR(20) NOT NULL,
  group_id NVARCHAR(512) NOT NULL,
  group_name NVARCHAR(255) NULL,
  notes NVARCHAR(255) NULL,
  is_active INT NOT NULL CONSTRAINT DF_ba_dgm_active DEFAULT 1
);
GO
IF COL_LENGTH('users', 'notify_enroll') IS NULL ALTER TABLE users ADD notify_enroll INT NOT NULL CONSTRAINT DF_ba_user_enroll DEFAULT 0;
IF COL_LENGTH('departments', 'notify_group_idf') IS NULL ALTER TABLE departments ADD notify_group_idf INT NOT NULL CONSTRAINT DF_ba_dept_group_idf DEFAULT 0;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'notify_rules')
CREATE TABLE notify_rules (
  scope NVARCHAR(16) NOT NULL,
  scope_id INT NOT NULL,
  kind NVARCHAR(64) NOT NULL,
  email INT NOT NULL CONSTRAINT DF_ba_nr_email DEFAULT 0,
  in_app INT NOT NULL CONSTRAINT DF_ba_nr_app DEFAULT 0,
  noc INT NOT NULL CONSTRAINT DF_ba_nr_noc DEFAULT 0,
  CONSTRAINT PK_ba_notify_rules PRIMARY KEY (scope, scope_id, kind)
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'notify_claims')
CREATE TABLE notify_claims (
  dedupe_key NVARCHAR(255) NOT NULL,
  audience NVARCHAR(64) NOT NULL,
  channel NVARCHAR(16) NOT NULL,
  announced INT NOT NULL CONSTRAINT DF_ba_nc_ann DEFAULT 0,
  note NVARCHAR(MAX) NULL,
  created_at NVARCHAR(32) NOT NULL,
  CONSTRAINT PK_ba_notify_claims PRIMARY KEY (dedupe_key, audience, channel)
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'notifications')
CREATE TABLE notifications (
  id INT IDENTITY(1,1) PRIMARY KEY,
  user_id INT NULL,
  kind NVARCHAR(64) NOT NULL,
  title NVARCHAR(255) NOT NULL,
  message NVARCHAR(MAX) NOT NULL,
  severity NVARCHAR(16) NOT NULL,
  noc INT NOT NULL CONSTRAINT DF_ba_notes_noc DEFAULT 0,
  department_id INT NULL,
  group_id INT NULL,
  device_id INT NULL,
  dedupe_key NVARCHAR(255) NOT NULL,
  created_at NVARCHAR(32) NOT NULL,
  read_at NVARCHAR(32) NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'notify_system')
CREATE TABLE notify_system (
  kind NVARCHAR(64) NOT NULL PRIMARY KEY,
  is_open INT NOT NULL,
  message NVARCHAR(MAX) NULL,
  updated_at NVARCHAR(32) NOT NULL
);
GO
IF COL_LENGTH('devices', 'switch_role') IS NULL ALTER TABLE devices ADD switch_role NVARCHAR(16) NULL;
GO
IF COL_LENGTH('devices', 'switch_vrrp') IS NULL ALTER TABLE devices ADD switch_vrrp INT NULL;
GO
IF COL_LENGTH('devices', 'topology_exclude') IS NULL ALTER TABLE devices ADD topology_exclude INT NULL;
GO
IF COL_LENGTH('devices', 'switch_stack') IS NULL ALTER TABLE devices ADD switch_stack INT NULL;
GO
IF COL_LENGTH('devices', 'switch_member') IS NULL ALTER TABLE devices ADD switch_member INT NULL;
GO
IF COL_LENGTH('devices', 'stack_role') IS NULL ALTER TABLE devices ADD stack_role NVARCHAR(16) NULL;
GO
IF COL_LENGTH('devices', 'stack_master_id') IS NULL ALTER TABLE devices ADD stack_master_id INT NULL;
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_stack_members')
CREATE TABLE switch_stack_members (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  member_no INT NOT NULL,
  position_u INT NOT NULL,
  u_height INT NOT NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'ix_switch_stack_members_device' AND object_id = OBJECT_ID('switch_stack_members'))
CREATE INDEX ix_switch_stack_members_device ON switch_stack_members(device_id);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_links')
CREATE TABLE switch_links (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  local_ifindex INT NULL,
  local_port NVARCHAR(128) NULL,
  neighbor_device_id INT NULL,
  neighbor_name NVARCHAR(255) NULL,
  neighbor_ip NVARCHAR(64) NULL,
  neighbor_port NVARCHAR(128) NULL,
  platform NVARCHAR(128) NULL,
  capabilities INT NULL,
  source NVARCHAR(16) NOT NULL CONSTRAINT DF_switch_links_source DEFAULT 'cdp',
  seen_at NVARCHAR(32) NOT NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_switch_links_device' AND object_id = OBJECT_ID(N'switch_links'))
  CREATE INDEX ix_switch_links_device ON switch_links(device_id);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_walk')
CREATE TABLE switch_walk (
  device_id INT NOT NULL PRIMARY KEY,
  requested INT NOT NULL CONSTRAINT DF_switch_walk_req DEFAULT 0,
  last_attempt NVARCHAR(32) NULL,
  last_success NVARCHAR(32) NULL,
  error_class NVARCHAR(32) NULL,
  neighbor_count INT NULL,
  switch_count INT NULL
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_entity')
CREATE TABLE switch_entity (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  member_no INT NULL,
  ent_name NVARCHAR(128) NULL,
  serial NVARCHAR(128) NULL,
  model NVARCHAR(128) NULL,
  firmware NVARCHAR(64) NULL,
  read_at NVARCHAR(32) NOT NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_switch_entity_device' AND object_id = OBJECT_ID(N'switch_entity'))
  CREATE INDEX ix_switch_entity_device ON switch_entity(device_id);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_if_stat')
CREATE TABLE switch_if_stat (
  device_id INT NOT NULL,
  if_index INT NOT NULL,
  if_name NVARCHAR(128) NULL,
  oper_status INT NULL,
  speed_mbps INT NULL,
  in_octets NVARCHAR(32) NULL,
  out_octets NVARCHAR(32) NULL,
  prev_in_octets NVARCHAR(32) NULL,
  prev_out_octets NVARCHAR(32) NULL,
  prev_read_at NVARCHAR(32) NULL,
  read_at NVARCHAR(32) NOT NULL,
  CONSTRAINT PK_switch_if_stat PRIMARY KEY (device_id, if_index)
);
GO
IF NOT EXISTS (SELECT * FROM sys.tables WHERE name = 'switch_if_samples')
CREATE TABLE switch_if_samples (
  id INT IDENTITY(1,1) PRIMARY KEY,
  device_id INT NOT NULL,
  if_index INT NOT NULL,
  if_name NVARCHAR(128) NULL,
  oper_status INT NULL,
  speed_mbps INT NULL,
  in_octets NVARCHAR(32) NULL,
  out_octets NVARCHAR(32) NULL,
  read_at NVARCHAR(32) NOT NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_switch_if_samples_device' AND object_id = OBJECT_ID(N'switch_if_samples'))
  CREATE INDEX ix_switch_if_samples_device ON switch_if_samples(device_id, read_at);
GO

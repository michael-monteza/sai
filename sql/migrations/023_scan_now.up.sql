-- Phase 14: "Scan now". An administrator asks an agent for a scan; the agent sees the request in its next heartbeat reply and the request is cleared when its inventory arrives.
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS scan_requested_at DATETIME NULL;
ALTER TABLE collectors ADD COLUMN IF NOT EXISTS scan_requested_by VARCHAR(100) NULL;

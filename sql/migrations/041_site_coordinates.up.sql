-- Asset map: a site can have a position (WGS84 degrees). Both or neither; sites without one are listed as "not placed" on the map.
ALTER TABLE sites ADD COLUMN IF NOT EXISTS latitude  DECIMAL(9,6) NULL;
ALTER TABLE sites ADD COLUMN IF NOT EXISTS longitude DECIMAL(9,6) NULL;

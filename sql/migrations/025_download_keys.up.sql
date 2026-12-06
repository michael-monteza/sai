-- Downloads page: a ready-to-connect collector bundle needs the company enrollment key again after it was first shown.
-- Only the hash was stored before. The key is now also kept encrypted (libsodium secretbox, config/app.key) so a download can embed it
-- without replacing the key each time. Companies created before this keep NULL until a bundle is first built or the key is regenerated.
ALTER TABLE tenants ADD COLUMN IF NOT EXISTS enrollment_key_enc TEXT NULL;

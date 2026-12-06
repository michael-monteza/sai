-- A policy can point to the real document (SharePoint, wiki, PDF on an intranet). Only http(s) links are accepted by the API.
ALTER TABLE policies ADD COLUMN IF NOT EXISTS document_url VARCHAR(500) NULL AFTER description;

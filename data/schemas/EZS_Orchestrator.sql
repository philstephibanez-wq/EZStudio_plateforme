CREATE TABLE job_queue (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, source VARCHAR(50) NOT NULL, status VARCHAR(20) NOT NULL, payload CLOB NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, progress INTEGER NOT NULL DEFAULT 0, has_error INTEGER NOT NULL DEFAULT 0, error_message TEXT DEFAULT NULL, attempts INTEGER NOT NULL DEFAULT 0, worker_pid INTEGER DEFAULT NULL);

CREATE INDEX idx_job_queue_source_status
ON job_queue (source, status);

CREATE INDEX idx_job_queue_status_created
ON job_queue (status, created_at, id);

CREATE UNIQUE INDEX ezs_fifo_active_song_uq ON job_queue (source, COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')), CAST(json_extract(payload, '$.song_id') AS TEXT)) WHERE status IN ('waiting','progressing','cancelling') AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> '' AND CAST(json_extract(payload, '$.song_id') AS TEXT) <> '' AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> 'profile_chatgpt';

CREATE UNIQUE INDEX ezs_fifo_active_expertise_uq ON job_queue (source, COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')), CAST(json_extract(payload, '$.song_id') AS TEXT), COALESCE(CAST(json_extract(payload, '$.run_id') AS INTEGER),0), COALESCE(CAST(json_extract(payload, '$.prompt_revision_id') AS INTEGER),0)) WHERE status IN ('waiting','progressing','cancelling') AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) <> '' AND CAST(json_extract(payload, '$.song_id') AS TEXT) <> '' AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) = 'profile_chatgpt';

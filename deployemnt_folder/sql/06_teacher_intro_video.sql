-- ---------------------------------------------------------------------------
-- Teacher self-introduction video (hybrid storage)
-- Date: 2026-06-22
--
-- Adds two nullable columns to `teachers`:
--   intro_video_url  -- external embed link (YouTube / Vimeo), OR
--   intro_video_file -- filename of a video uploaded to uploads/teacher_videos
-- Only one is ever set at a time. Mirrors ensure_teacher_video_columns() in
-- includes/functions.php.
--
-- A Release Control flag `feature_teacher_videos` ships HIDDEN (is_enabled = 0):
-- enable it under Admin -> Feature Flags once teachers are briefed and the
-- uploads/teacher_videos folder is confirmed writable in production.
--
-- Deploy notes:
--   * Ensure uploads/teacher_videos/ exists and is writable by the web user
--     (the app will mkdir it at runtime, but pre-creating avoids surprises).
--   * Direct uploads are bounded by PHP upload_max_filesize / post_max_size.
--     For longer videos, teachers should use the YouTube/Vimeo link option.
--
-- NOTE: run once. MySQL does not support ADD COLUMN IF NOT EXISTS; if this has
-- already been applied (e.g. auto-created at runtime), skip the ALTER.
-- ---------------------------------------------------------------------------

ALTER TABLE teachers
    ADD COLUMN intro_video_url  VARCHAR(500) NULL,
    ADD COLUMN intro_video_file VARCHAR(255) NULL;

INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('feature_teacher_videos', 'Teacher Intro Videos',
        'Let teachers add a self-introduction video (embed link or upload) to their profile.',
        'Portals', 0);

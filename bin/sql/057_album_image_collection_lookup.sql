-- Aggregated collection favorites/download previews depend on selecting active
-- images from many child albums. Keep the migration idempotent because startup
-- replays all SQL migrations with mysql --force.
SET @index_exists = (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'album_images'
      AND index_name = 'idx_album_active_sequence'
);
SET @add_index = IF(
    @index_exists = 0,
    'ALTER TABLE album_images ADD INDEX idx_album_active_sequence (album, active, sequence, id)',
    'SELECT 1'
);
PREPARE album_collection_index_statement FROM @add_index;
EXECUTE album_collection_index_statement;
DEALLOCATE PREPARE album_collection_index_statement;

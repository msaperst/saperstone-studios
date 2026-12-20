-- One album may belong to several collections, independently ordered.
-- Preserve existing relationships before retiring writes to albums.parent.
CREATE TABLE IF NOT EXISTS album_collection_memberships (
    collection_id INT(11) NOT NULL,
    album_id INT(11) NOT NULL,
    sortOrder INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (collection_id, album_id),
    KEY idx_membership_album (album_id, collection_id),
    CONSTRAINT fk_membership_collection FOREIGN KEY (collection_id) REFERENCES albums(id) ON DELETE CASCADE,
    CONSTRAINT fk_membership_album FOREIGN KEY (album_id) REFERENCES albums(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- INSERT IGNORE ensures repeat starts cannot re-order existing membership.
INSERT IGNORE INTO album_collection_memberships (collection_id, album_id, sortOrder)
SELECT a.parent, a.id, COALESCE(a.collectionOrder, 0)
FROM albums a JOIN albums c ON c.id = a.parent AND c.isCollection = 1
WHERE a.parent IS NOT NULL AND a.isCollection = 0;

-- Deprecated columns remain for compatibility with the existing baseline schema,
-- but must be empty so a later container restart cannot resurrect removed memberships.
UPDATE albums a
JOIN album_collection_memberships m ON m.collection_id = a.parent AND m.album_id = a.id
SET a.parent = NULL, a.collectionOrder = NULL
WHERE a.parent IS NOT NULL;

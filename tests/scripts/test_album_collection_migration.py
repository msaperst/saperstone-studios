"""Guard the irreversible part of the many-to-many album migration."""
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
MIGRATION = ROOT / "bin/sql/056_album_collection_memberships.sql"


class AlbumCollectionMigrationTests(unittest.TestCase):
    def test_migration_is_repeatable_and_preserves_existing_memberships(self):
        sql = MIGRATION.read_text(encoding="utf-8")
        self.assertIn("CREATE TABLE IF NOT EXISTS album_collection_memberships", sql)
        self.assertIn("PRIMARY KEY (collection_id, album_id)", sql)
        self.assertIn("KEY idx_membership_album (album_id, collection_id)", sql)
        self.assertEqual(2, sql.count("ON DELETE CASCADE"))
        self.assertIn("INSERT IGNORE INTO album_collection_memberships", sql)
        self.assertIn("COALESCE(a.collectionOrder, 0)", sql)
        self.assertIn("JOIN albums c ON c.id = a.parent AND c.isCollection = 1", sql)
        self.assertLess(
            sql.index("INSERT IGNORE INTO album_collection_memberships"),
            sql.index("UPDATE albums a"),
        )

    def test_legacy_parent_is_cleared_only_after_successful_backfill(self):
        sql = MIGRATION.read_text(encoding="utf-8")
        self.assertIn(
            "JOIN album_collection_memberships m ON m.collection_id = a.parent AND m.album_id = a.id",
            sql,
        )
        self.assertIn(
            "SET a.parent = NULL, a.collectionOrder = NULL", sql
        )
        self.assertIn("WHERE a.parent IS NOT NULL;", sql)
        self.assertNotIn("DELETE FROM albums", sql)
        self.assertNotIn("DROP TABLE", sql)


if __name__ == "__main__":
    unittest.main()

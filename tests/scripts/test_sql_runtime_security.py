"""Regression checks for the SQL image's Go toolchain and reviewed CVE exceptions."""

import importlib.util
import json
import re
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
DOCKERFILE = ROOT / ".docker/sql/Dockerfile"
ALLOWLIST = ROOT / ".github/container-scan-allowlist.json"
SCAN_SUMMARY = ROOT / ".github/scripts/container-scan-summary.py"


def uses_fixed_gosu_toolchain(text):
    """Require the Go version with the November 2026 security fixes, including GO-2026-6859."""
    match = re.findall(r"^FROM\s+golang:1\.26\.(\d+)-bookworm\s+AS\s+gosu-builder\s*$",
                       text, flags=re.MULTILINE)
    return len(match) == 1 and int(match[0]) >= 11


class SqlRuntimeSecurityTests(unittest.TestCase):
    def test_gosu_builder_uses_fixed_go_standard_library(self):
        self.assertTrue(
            uses_fixed_gosu_toolchain(DOCKERFILE.read_text(encoding="utf-8")),
            "gosu must be rebuilt with Go 1.26.11+ for the November security release",
        )

    def test_rejects_old_or_unpinned_go_base_images(self):
        for image in (
            "golang:1.26.10-bookworm",
            "golang:1.26.9-bookworm",
            "golang:1.26-bookworm",
            "golang:1.27.2-bookworm",
            "golang:1.26.11-alpine",
        ):
            with self.subTest(image=image):
                self.assertFalse(
                    uses_fixed_gosu_toolchain(f"FROM {image} AS gosu-builder\n")
                )
        self.assertTrue(
            uses_fixed_gosu_toolchain(
                "FROM golang:1.26.11-bookworm AS gosu-builder\n"
            )
        )

    def test_fips_exceptions_are_documented_without_suppressing_go_advisory(self):
        entries = json.loads(ALLOWLIST.read_text(encoding="utf-8"))["entries"]
        reasons = {entry["rule_id"]: entry["reason"] for entry in entries}
        for name in ("openssl", "openssl-libs"):
            key = f"ELSA-2026-500448-{name}"
            with self.subTest(package=name):
                self.assertIn(key, reasons)
                self.assertIn("_fips", reasons[key].lower())
                self.assertIn("ELSA-2026-77396", reasons[key])

        for name in ("openssl", "openssl-libs"):
            key = f"ELSA-2026-500659-{name}"
            with self.subTest(package=name):
                self.assertIn(key, reasons)
                self.assertIn("_fips", reasons[key])
                self.assertIn("ELSA-2026-98484", reasons[key])
                self.assertIn("1:3.5.9-1.0.1.el9_9", reasons[key])

        # Go findings must be fixed by rebuilding the binary, not exempted.
        for advisory in ("GO-2026-6809", "GO-2026-6859", "CVE-2026-97034",
                         "CVE-2026-97043", "CVE-2026-97035", "CVE-2026-97036",
                         "CVE-2026-97033", "CVE-2026-97037", "CVE-2026-97038",
                         "CVE-2026-97039", "CVE-2026-97054"):
            with self.subTest(advisory=advisory):
                self.assertNotIn(f"{advisory}-stdlib", reasons)

    def test_december_openssl_fips_exception_matches_reviewed_standard_stream(self):
        entries = json.loads(ALLOWLIST.read_text(encoding="utf-8"))["entries"]
        reasons = {entry["rule_id"]: entry["reason"] for entry in entries}
        for package in ("openssl", "openssl-libs"):
            with self.subTest(package=package):
                reason = reasons[f"ELSA-2026-500743-{package}"]
                self.assertIn("10", reason)
                self.assertIn("_fips", reason)
                self.assertIn("1:3.5.10-1.0.1.el9_9", reason)
                self.assertIn("ELSA-2026-111466", reason)
                self.assertIn("ELSA-2026-500743", reason)
                self.assertIn("Re-review", reason)

    def test_only_verified_fips_findings_are_exempted(self):
        spec = importlib.util.spec_from_file_location("container_scan_summary", SCAN_SUMMARY)
        scanner = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(scanner)
        allowlist = scanner.load_allowlist(ALLOWLIST)
        findings = [
            {"rule_id": "ELSA-2026-500448-openssl", "severity": "high", "description": "FIPS"},
            {"rule_id": "ELSA-2026-500448-openssl-libs", "severity": "high", "description": "FIPS"},
            {"rule_id": "ELSA-2026-500659-openssl", "severity": "medium", "description": "FIPS"},
            {"rule_id": "ELSA-2026-500659-openssl-libs", "severity": "medium", "description": "FIPS"},
            {"rule_id": "ELSA-2026-500743-openssl", "severity": "high", "description": "FIPS"},
            {"rule_id": "ELSA-2026-500743-openssl-libs", "severity": "high", "description": "FIPS"},
            {"rule_id": "GO-2026-6809-stdlib", "severity": "low", "description": "Go stdlib"},
            {"rule_id": "GO-2026-6859-stdlib", "severity": "medium", "description": "Go stdlib"},
        ]
        self.assertEqual(
            findings[6:],
            scanner.actionable_fixable_findings(findings, allowlist),
        )


if __name__ == "__main__":
    unittest.main()

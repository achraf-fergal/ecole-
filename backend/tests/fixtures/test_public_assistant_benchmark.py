import json
import unittest
from collections import Counter
from pathlib import Path


class PublicAssistantBenchmarkFixtureTest(unittest.TestCase):
    def test_fixture_has_250_valid_tool_labeled_cases_in_the_requested_buckets(self):
        path = Path(__file__).with_name("public_assistant_benchmark.jsonl")
        rows = [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()]
        counts = Counter(row["category"] for row in rows)

        self.assertEqual(250, len(rows))
        self.assertEqual(250, len({row["id"] for row in rows}))
        self.assertEqual({
            "arabic_darija": 50,
            "darija_latin": 30,
            "english": 40,
            "french": 40,
            "sql_price": 10,
            "sql_schedule": 10,
            "sql_catalogue": 10,
            "hybrid": 25,
            "follow_up": 20,
            "security_unsupported": 15,
        }, dict(counts))
        self.assertTrue(all(row["query"].strip() and isinstance(row["expected_tools"], list) for row in rows))
        self.assertTrue(any(any("\u0600" <= char <= "\u06ff" for char in row["query"]) for row in rows if row["category"] == "arabic_darija"))
        self.assertFalse(any("\u00d9" in row["query"] or "\u00c3" in row["query"] for row in rows))


if __name__ == "__main__":
    unittest.main()

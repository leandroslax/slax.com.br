"""Exercise extracted SQL with synthetic rows. No PHP, HTTP or InnoDB emulation."""
from pathlib import Path
import re
import sqlite3
import unittest

ROOT = Path(__file__).resolve().parents[1]
QUEUE = (ROOT / 'inc/classification.php').read_text()
REVIEW = (ROOT / 'inc/classification_review.php').read_text()
DDL = (ROOT / 'sql/migrations/20261224_stage5.sql').read_text()


def sql(prefix, source=QUEUE):
    statement = re.search(r"""(['"])(""" + re.escape(prefix) + r""".*?)\1""", source, re.S)[2]
    return statement.replace(' FOR UPDATE', '')


class Classification(unittest.TestCase):
    def setUp(self):
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.create_function('NOW', 0, lambda: 100)
        db.executescript("""
            CREATE TABLE tickets(id,user_id,classification_revision,subject,status,closure_decision,
                closure_requested_at,closure_due_at,category,priority,assigned_to,sla_due_at,updated_at);
            INSERT INTO tickets VALUES(9,1,0,'SQL','open','none',NULL,NULL,'other','low',42,900,10);
            CREATE TABLE classification_mock(id INTEGER PRIMARY KEY,ticket_id,revision,tenant,requested_by,
                state,attempts,due,UNIQUE(ticket_id,revision));
        """)
        self.run_sql = db.execute
        self.run_sql(sql('INSERT INTO classification_mock('), (9, 0, 1, None))

    def test_owner_and_revision(self):
        for query in [sql('SELECT subject,status'), sql('SELECT * FROM classification_mock WHERE ticket_id', REVIEW)]:
            for key in [(9, 1, 0), (9, 2, 0), (9, 3, 0), (9, 1, 1), (8, 1, 0)]:
                self.assertEqual(bool(self.run_sql(query, key).fetchone()), key == (9, 1, 0))

    def test_dispatch_fence(self):
        query = sql("UPDATE classification_mock SET state='running'")
        self.run_sql("UPDATE classification_mock SET attempts=2,state='reserved',due=100")
        self.assertEqual(self.run_sql(query, (1, 2)).rowcount, 0)
        self.run_sql('UPDATE classification_mock SET due=101')
        self.assertEqual(self.run_sql(query, (1, 1)).rowcount, 0)
        self.assertEqual(self.run_sql(query, (1, 2)).rowcount, 1)
        self.assertEqual(self.run_sql(query, (1, 2)).rowcount, 0)

    def test_dedup(self):
        self.assertIn('UNIQUE(ticket_id,revision)', DDL)
        with self.assertRaises(sqlite3.IntegrityError):
            self.run_sql(sql('INSERT INTO classification_mock('), (9, 0, 1, 8))

    def test_apply_columns(self):
        self.run_sql(sql('UPDATE tickets SET', REVIEW), ('dba', 'high', 9))
        self.assertEqual(self.run_sql('SELECT category,priority,status,assigned_to,sla_due_at FROM tickets').fetchone(),
                         ('dba', 'high', 'open', 42, 900))
        self.assertNotIn('UPDATE tickets', QUEUE)
        self.assertIn('OLD.classification_revision + 1', DDL)


if __name__ == '__main__':
    unittest.main()

"""Run extracted statements in SQLite. No PHP, InnoDB locking or HTTP emulation."""
from pathlib import Path
import re
import sqlite3
import unittest

ROOT = Path(__file__).resolve().parents[1]
PHP = (ROOT/'inc/zabbix.php').read_text()
DDL = (ROOT/'sql/migrations/20261224_stage4.sql').read_text()


def sql(prefix, source=PHP):
    return re.search(r"""(['"])(""" + re.escape(prefix) + r""".*?)\1""", source, re.S)[2].replace(' FOR UPDATE', '')


class Ledger(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.run_sql = self.db.execute
        self.db.executescript("""
            PRAGMA foreign_keys=ON;
            CREATE TABLE users(id INTEGER PRIMARY KEY);
            CREATE TABLE tickets(id INTEGER PRIMARY KEY,public_id,user_id,subject,category,priority,status,
                description,sla_policy_id,sla_due_at,created_at,updated_at);
            INSERT INTO users VALUES(1),(2),(3);
        """)
        ddl = DDL.replace(' ENGINE=InnoDB','').replace(' DEFAULT CHARSET=utf8mb4','')
        ddl = ddl.replace(' CHARACTER SET ascii COLLATE ascii_bin','').replace(' CHARACTER SET ascii','').replace('INSERT IGNORE','INSERT OR IGNORE')
        ddl = ddl.replace('BIGINT UNSIGNED AUTO_INCREMENT','INTEGER').replace("ENUM('PROBLEM','RECOVERY')",'TEXT')
        ddl = re.sub(r'UNIQUE KEY \w+','UNIQUE',ddl).replace(' INDEX pending(ticket_id,id),','')
        for _ in range(2):
            self.db.executescript(ddl)
        for i, name in enumerate(['atlas','boreal','cirrus'], 1):
            self.run_sql("INSERT INTO zbx_source(instance,client_id,issued) VALUES (?,?,'2026-12-24')",(name,i))

    def record(self, name, event, problem, phase, ticket=None):
        self.run_sql(sql('INSERT INTO zbx_event'),(name,event,problem,phase,'disk_critical',4,ticket))

    def test_recovery_scope(self):
        for name in ('atlas','boreal','cirrus'):
            self.record(name,'11','10','RECOVERY')
        self.run_sql(sql('INSERT INTO tickets'),('LAB',2,'Disk','cloud','critical','Demo',None,'due','now','now'))
        self.run_sql(sql('UPDATE zbx_event'),(1,'boreal','10'))
        self.record('boreal','10','10','PROBLEM',1)
        self.assertEqual(self.run_sql('SELECT ticket_id FROM zbx_event ORDER BY id').fetchall(),
                         [(None,),(1,),(None,),(1,)])
        self.assertEqual(self.run_sql('SELECT user_id,status FROM tickets').fetchall(),[(2,'open')])
        detail = sql('SELECT e.instance', (ROOT/'admin/ticket.php').read_text())
        self.assertEqual(len(self.run_sql(detail,(1,2)).fetchall()),2)
        self.assertFalse(self.run_sql(detail,(1,3)).fetchall())

    def test_overlap_and_uniqueness(self):
        self.record('atlas','11','10','RECOVERY')
        for event, problem in [('11','10'),('12','10'),('11','12')]:
            with self.assertRaises(sqlite3.IntegrityError):
                self.record('atlas',event,problem,'RECOVERY')
        for event, problem in [('10','10'),('11','11'),('10','99'),('99','11')]:
            overlap = sql('SELECT * FROM zbx_event')
            self.assertTrue(self.run_sql(overlap,('atlas',problem,event,problem,event)).fetchall())
            self.assertFalse(self.run_sql(overlap,('cirrus',problem,event,problem,event)).fetchall())

    def test_fixed_windows(self):
        self.db.create_function('UNIX_TIMESTAMP',0,lambda: self.now)
        for prefix, source, args, limit in [('UPDATE zbx_source SET hits',PHP,('atlas',),60),
                ('UPDATE zbx_gate',(ROOT/'zabbix.php').read_text(),(),300)]:
            query = sql(prefix,source).replace(' DIV ',' / ').replace('IF(','IIF(')
            self.now = 61
            for _ in range(limit):
                self.assertEqual(self.run_sql(query,args).rowcount,1)
            self.assertEqual(self.run_sql(query,args).rowcount,0)
            self.now = 120
            self.assertEqual(self.run_sql(query,args).rowcount,1)


if __name__ == '__main__':
    unittest.main()

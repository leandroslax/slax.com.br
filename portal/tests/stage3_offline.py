"""SQLite compatibility checks for extracted SQL and an independent DEMO oracle.
No bootstrap, PHP execution, external files, network or persistent database.
"""
import re
import sqlite3
import unittest
from pathlib import Path
from datetime import datetime, timedelta

ROOT = Path(__file__).resolve().parents[1]
DDL = (ROOT / 'sql/migrations/20261224_stage3.sql').read_text()
DEMO = (ROOT / 'inc/demo.php').read_text()


class Candidate(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.db.create_function('NOW', 0, lambda: '2026-12-24 10:00:00')
        self.db.executescript("""
            CREATE TABLE tickets(id INTEGER PRIMARY KEY, public_id UNIQUE, user_id,subject,
                description,category,priority,status,assigned_to,assigned_at,created_at,
                updated_at,sla_due_at,closure_requested_at,closure_due_at,closure_decision,
                closed_at,closure_note);
            CREATE TABLE service_event(id INTEGER PRIMARY KEY,ticket_id,happened,kind,value_text);
            CREATE TABLE service_snapshot(ticket_id PRIMARY KEY);
        """)

    def test_conservative_repeat_backfill(self):
        sql = DDL[DDL.index('INSERT INTO service_event'):].split(';',1)[0]
        for n, (status,closed) in enumerate([
                ('closed','2026-12-10'),('open','2026-12-11'),('closed',None),
                ('closed','2026-10-10'),('closed','2026-12-31'),('closed','2026-12-11')],1):
            self.db.execute("INSERT INTO tickets(id,status,created_at,closed_at) VALUES (?,?,'2026-12-01',?)",(n,status,closed))
        self.db.execute('INSERT INTO service_snapshot VALUES (6)')
        for _ in range(2):
            self.db.execute(sql)
        self.assertEqual(self.db.execute('SELECT ticket_id,happened,value_text FROM service_event').fetchall(),
                         [(1,'2026-12-10','closed')])

    def test_seed_insert_and_identity_collision(self):
        sql = re.search(r'"(INSERT INTO tickets\(.*?\))"',DEMO,re.S)[1]
        args = ['DE30260C-0001',1,'[DEMO] Oracle','LAB','normal','open',None,None,
                '2026-12-01','2026-12-01',None,None,None,'none',None,None]
        self.db.execute(sql,args)
        self.assertEqual(self.db.execute('SELECT category,priority,user_id FROM tickets').fetchone(),('dba','normal',1))
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute(sql,args)

    def test_policy_scope_precedence(self):
        self.db.executescript("""
            CREATE TABLE sla_policies(id,client_id,priority,is_active,is_default);
            INSERT INTO sla_policies VALUES (1,NULL,'normal',1,1),(2,1,'normal',1,0),
              (3,2,'normal',0,1),(4,2,'high',1,1),(5,NULL,'normal',1,0);
        """)
        code=(ROOT/'inc/service.php').read_text()
        sql=re.search(r"'(SELECT \* FROM sla_policies .*?LIMIT 1)'",code,re.S)[1]
        for tenant,choice,want in [(1,1,2),(2,2,1),(2,5,5),(2,4,1)]:
            self.assertEqual(self.db.execute(sql,('normal',tenant,choice)).fetchone()[0],want)

    def test_reference_oracle(self):
        # Separate arithmetic for expected totals, not execution of the PHP generator.
        self.assertIn('foreach ([10,11,12]',DEMO)
        self.assertIn('$i<24',DEMO)
        self.assertIn('$slot=($group+$phase)%4',DEMO)
        self.assertIn("service_time('2026-12-24 09:00')",DEMO)
        holidays=set(re.findall(r"'(2026-\d\d-\d\d)'",DEMO))
        for month in (10,11,12):
            date=datetime(2026,month,1,9)
            dates=[]
            while len(dates)<24:
                if date.weekday()<5 and date.date().isoformat() not in holidays:
                    dates.extend([date,date+timedelta(hours=1)])
                date+=timedelta(days=1)
            self.assertLess(dates[-1].day,20)
        rows=[(phase,group%2,(phase+group)%4) for group in range(4) for phase in range(6)]
        reply=[(3 if late else .25)<=[1,2,4,8][slot] for phase,late,slot in rows if phase]
        resolution=[phase!=3 and (10 if late else 2)<=[4,8,16,32][slot] for phase,late,slot in rows if phase>=3]
        self.assertEqual((sum(reply),len(reply),sum(resolution),len(resolution)),(15,20,6,12))
        active=sum(phase in (0,1,2,5) for phase,_,_ in rows)
        self.assertEqual((active*2,active*2+len(rows)-len(resolution)+4,30*len(reply)),(32,48,600))


if __name__=='__main__':
    unittest.main()

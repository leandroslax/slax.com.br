"""Offline SQL fragment and wiring checks. No PHP, bootstrap, configuration or server."""
from pathlib import Path
import re
import sqlite3
import unittest

ROOT = Path(__file__).resolve().parents[1]


def source(name):
    return (ROOT / (name + ".php")).read_text(encoding="utf-8")


def query(name, pattern):
    return re.search(pattern, source(name), re.S).group(1)


class RouteScope(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.addCleanup(self.db.close)
        self.db.create_function("NOW", 0, lambda: "2026-01-01")
        self.db.executescript("""
            CREATE TABLE users(id, full_name, company_name, email, account_type);
            INSERT INTO users VALUES (1,'A','A','a@example.test','client'),
                (2,'B','B','b@example.test','client'),(7,'C','C','c@example.test','admin');
            CREATE TABLE tickets(id, public_id, user_id, category, assigned_to,
                                 subject, status, priority, updated_at, description);
            INSERT INTO tickets VALUES
                (1,'T1',1,'dba',NULL,'match','open','normal',1,''),
                (2,'T2',2,'cloud',NULL,'match','open','normal',2,''),
                (3,'T3',2,'dba',9,'match','open','normal',3,''),
                (4,'T4',1,'cloud',7,'match','open','normal',4,'');
            CREATE TABLE chat_threads(id, ticket_id, client_user_id, status, last_message_at, created_at, updated_at);
            INSERT INTO chat_threads(id, ticket_id, client_user_id) VALUES (1,1,1),(2,2,2),(3,3,2),(4,4,1),(5,1,2),(6,88,1);
            CREATE TABLE ticket_time_entries(id, ticket_id, ended_at, duration_minutes, note);
            INSERT INTO ticket_time_entries VALUES (10,1,NULL,NULL,NULL),(11,2,NULL,NULL,NULL);
        """)
        # Supply a synthetic scope at the PHP interpolation point. PHP policy is tested separately.
        self.scope = " AND (t.assigned_to = 7 OR (t.assigned_to IS NULL AND t.category = 'dba'))"

    def test_admin_search_and_report(self):
        sql = query("inc/portal_v2", r'function portal_global_search.*?"(SELECT t.public_id.*?LIMIT 10)"')
        rows = self.db.execute(sql.replace("{$scopeSql}", self.scope),
                               {f"q{i}": "%match%" for i in range(1, 5)})
        self.assertEqual([r[0] for r in rows], ["T4", "T1"])
        self.db.executescript("""
            ALTER TABLE tickets ADD COLUMN created_at;
            UPDATE tickets SET created_at='2026-01-01';
            CREATE TABLE service_snapshot(ticket_id,policy_json,source,response_due,resolution_due);
            CREATE TABLE service_event(id,ticket_id,kind,happened,value_text,reason);
            INSERT INTO service_event SELECT id,id,'status',created_at,'open',NULL FROM tickets;
            UPDATE ticket_time_entries SET ended_at='2026-01-10',duration_minutes=30;
        """)
        code=source("inc/metrics")
        base=query("inc/metrics",r'\$base="([^"]+)"')
        where=query("inc/metrics",r'\$where="([^"]+)"')
        queries=re.findall(r'\["(SELECT [^"]+)"',code)
        self.assertEqual(len(queries),3)
        for scope,expected in [(self.scope,[1,4]),(" AND t.user_id = :scope_uid",[2,3]),(" AND 1=0",[])]:
            for index,sql in enumerate(queries):
                self.assertIn("$where",sql)
                sql=sql.replace("$base",base).replace("$where",where.replace("{$scopeSql}",scope))
                args=dict(cut="2026-02-01",event_end="2026-02-01",start="2026-01-01",work_end="2026-02-01",scope_uid=2)
                ids=[r[0] for r in self.db.execute(sql,args)]
                self.assertEqual(ids, [i for i in expected if index!=2 or i<=2])

    def test_chat_direct_id_and_mismatched_owner(self):
        sql = query("inc/chat", r"function portal_chat_thread_by_id.*?'(SELECT .*?LIMIT 1)'")
        for scope, expected in [(self.scope, [1, 4]), ("", [1, 2, 3, 4]), (" AND 1 = 0", [])]:
            statement = sql.replace("' . $scopeSql . '", scope)
            visible = [i for i in range(1, 7) if self.db.execute(statement, {"id": i}).fetchone()]
            self.assertEqual(visible, expected)

    def test_chat_creation_checks_both_scope_and_owner(self):
        sql = query("inc/chat", r"'(INSERT INTO chat_threads.*?)'") + self.scope
        self.db.execute("DELETE FROM chat_threads")
        for ticket, owner, expected in [(2, 2, 0), (1, 2, 0), (1, 1, 1)]:
            args = {"ticket_id": ticket, "client_user_id": owner}
            self.assertEqual(self.db.execute(sql, args).rowcount, expected)

    def test_client_search_and_reports(self):
        sql = query("inc/portal_v2", r"function portal_global_search.*?'(SELECT t.public_id.*?LIMIT 12)'")
        sql = sql.replace("' . $scopeSql . '", " AND t.user_id = :scope_uid")
        for uid, expected in [(1, ["T4", "T1"]), (2, ["T3", "T2"])]:
            args = dict(q1="%", q2="%", q3="%", scope_uid=uid)
            self.assertEqual([r[0] for r in self.db.execute(sql, args)], expected)
        for route in ("dashboard","meu-relatorio","admin/index","admin/reports"):
            self.assertIn("report_request($pdo)",source(route))
            self.assertLess(source(route).index("portal_require_"),source(route).index("report_request"))
        self.assertIn("portal_ticket_scope_sql()",source("inc/metrics"))
        self.assertIn("WHERE t.user_id = :user_id", source("time-report"))

    def test_billing_aggregates_only_visible_entries(self):
        sql = query("inc/time", r'function portal_billing_summary.*?"(SELECT\s.*?ORDER BY total_minutes DESC)"')
        self.db.execute("UPDATE ticket_time_entries SET ended_at = NOW(), duration_minutes = 30")
        sql = sql.replace("{$where}", "te.ended_at IS NOT NULL" + self.scope)
        self.assertEqual([(r[0], r[-1]) for r in self.db.execute(sql)], [("A", 30)])

    def test_timer_cannot_stop_other_ticket_or_overwrite(self):
        sql = query("inc/time", r"'(UPDATE ticket_time_entries.*?)'")
        args = dict(id=11, ticket_id=1, duration=10, note="test")
        self.assertEqual(self.db.execute(sql, args).rowcount, 0)
        args["id"] = 10
        self.assertEqual(self.db.execute(sql, args).rowcount, 1)
        self.assertEqual(self.db.execute(sql, args).rowcount, 0)

    def test_commercial_target_filter(self):
        scope = query("admin/clients", r'\$accountScope = portal_is_ceo\(\) \? .*? : "(.*?)";')
        for target, expected in [(1, True), (7, False), (99, False)]:
            row = self.db.execute("SELECT id FROM users WHERE id = :id" + scope, {"id": target}).fetchone()
            self.assertEqual(bool(row), expected)
        code = source("admin/clients")
        self.assertIn("$sql .= ' WHERE id = :id' . $accountScope", code)
        self.assertLess(code.index("portal_authorize(portal_can_register_clients())"), code.index("FROM users"))
        self.assertLess(code.index("portal_can_manage_account($accountType)"), code.index("UPDATE users"))

    def test_route_wiring(self):
        for name in ("admin/index", "admin/agenda"):
            queries = re.findall(r'"\s*(SELECT\s[^"]*?FROM tickets t[^"]*)",\s*\$scopeParams', source(name), re.S)
            self.assertGreater(len(queries), 0)
            self.assertEqual(len(queries), source(name).count("FROM tickets t"))
            for sql in queries:
                self.assertIn("{$scopeSql}", sql)
        for name in ("admin/ticket", "ticket"):
            code = source(name)
            guard = code.index("portal_authorize(portal_ticket_can_act(")
            self.assertLess(code.index("portal_verify_csrf()"), guard)
            self.assertLess(guard, code.index("if ($action ==="))
        chat = source("inc/chat").split("function portal_chat_messages")[0]
        self.assertEqual(chat.count("FROM chat_threads ct"), chat.count("AND t.user_id = ct.client_user_id"))
        self.assertEqual(chat.count("$scopeParams + [") + chat.count("        $scopeParams\n"), 6)
        api = source("chat-api")
        self.assertLess(api.index("portal_verify_csrf()"), api.index("portal_chat_thread_for_ticket("))
        self.assertLess(api.index("portal_chat_can_access("), api.index("portal_chat_send_message("))
        self.assertNotIn("bootstrap", source("chat-check"))
        self.assertEqual(source("inc/time").count("portal_ticket_scope_sql()"), 4)


if __name__ == "__main__":
    unittest.main()

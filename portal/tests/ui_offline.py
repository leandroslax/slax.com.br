"""Offline source contracts and synthetic SQL. No PHP execution or browser."""
from pathlib import Path
import re
import sqlite3
import unittest

ROOT = Path(__file__).resolve().parents[1]


def read(path):
    return (ROOT / path).read_text()


class PortalUI(unittest.TestCase):
    def test_filter_scope(self):
        code = read("inc/portal_v2.php").split("function portal_filter_people")[1]
        self.assertIn("if (!portal_is_admin()) return []", code)
        self.assertIn("[$scope,$params]=portal_ticket_scope_sql()", code)
        queries = re.findall(r'"(SELECT DISTINCT .*?)"', code, re.S)
        self.assertEqual(len(queries), 2)
        db = sqlite3.connect(":memory:")
        self.addCleanup(db.close)
        db.executescript("""
            CREATE TABLE users(id,account_type,is_active,company_name,full_name);
            CREATE TABLE tickets(user_id,assigned_to,category);
            INSERT INTO users VALUES
                (1,'client',1,'A','private'),(2,'client',1,'B','private'),
                (3,'client',0,'inactive','private'),(4,'client',1,'unused','private'),
                (7,'admin',1,'private','Seven'),(8,'admin',1,'private','Eight'),
                (9,'admin',0,'private','inactive');
            INSERT INTO tickets VALUES (1,7,'other'),(1,7,'other'),(2,8,'other'),
                (1,NULL,'dba'),(3,9,'dba');
        """)
        for scope, expected in [
            ("", [[(1,"A"),(2,"B")],[(8,"Eight"),(7,"Seven")]]),
            (" AND (t.assigned_to=:uid OR (t.assigned_to IS NULL AND t.category='dba'))",
             [[(1,"A")],[(7,"Seven")]]),
            (" AND t.assigned_to IS NULL", [[(1,"A")],[]]),
            (" AND 1=0", [[],[]]),
        ]:
            actual = [db.execute(q.replace("{$scope}", scope), {"uid":7}).fetchall() for q in queries]
            self.assertEqual(actual, expected)
        tickets = read("admin/tickets.php")
        selector = tickets.split('<select name="analyst">')[1].split('</select>')[0]
        self.assertIn('$filterTechnicians', selector)
        self.assertNotIn('$analysts', selector)

    def test_screen_and_exports(self):
        code = read("inc/report.php")
        view = code.split("function report_view")[1].split("function report_bars")[0]
        self.assertNotIn("<style", view)
        self.assertIn("report_view($r,'print')", code)
        self.assertIn("$screen?'p-report':'brief'", view)
        self.assertIn("portal_e($description)", view)
        self.assertIn("reference=1&amp;source=demo", view)
        self.assertIn("http_build_query($filters+['format'=>$fmt])", view)
        for fmt in ("csv","json","download","print","pdf"):
            self.assertIn("'"+fmt+"'=>", view)
        self.assertNotIn("Use os códigos", view)
        self.assertIn("if (!$screen): ?><br>", view)
        self.assertEqual(view.count('class="p-report-scroll"'), view.count('<table><thead>'))
        self.assertEqual(len(re.findall(r"<details(?:\s[^>]*)?>", view)), view.count("</details>"))
        for route in ("admin/index.php","dashboard.php"):
            page = read(route)
            self.assertLess(page.index("<h1>"), page.index("report_view("))
            self.assertLess(page.index("report_view("), page.index("p-live-heading"))

    def test_mobile_structure(self):
        css = read("portal-v2.css").split("/* Indicadores no aplicativo")[1]
        self.assertEqual(css.count("{"), css.count("}"))
        for cols in (2,4,7):
            self.assertIn(f"repeat({cols}, minmax(0, 1fr))", css)
        self.assertIn(".p-report-scroll { overflow-x: auto", css)
        self.assertIn(":focus-visible", css)
        for page in ("admin/clients.php","admin/slas.php"):
            self.assertNotIn('class="p-table-scroll"', read(page))
            self.assertIn('class="portal-table-wrap" tabindex="0"', read(page))
        for page in ("new-ticket.php","admin/new-ticket.php"):
            self.assertNotRegex(read(page), r'p-ticket-layout"[^>]*grid-template-columns')
        self.assertEqual(read("admin/time-report.php").count("<table "), 4)
        self.assertEqual(read("admin/time-report.php").count('class="portal-table-wrap"'), 4)

    def test_permissions_and_mock_template(self):
        for page in ("inc/layout.php","search.php","inc/portal_v2.php"):
            self.assertIn("portal_admin_route_allowed('conhecimento.php','GET')", read(page))
        panel = read("inc/classification_review.php").split("function classification_panel")[1]
        self.assertLess(panel.index("classification_allowed"), panel.index("<section"))
        self.assertIn("portal_csrf_input()", panel)
        for action in ("request","accept","edit","reject"):
            self.assertIn(f'value="mock_{action}"', panel)
        self.assertIn('role="alert"', panel)
        self.assertIn('role="status"', panel)
        self.assertNotIn("classification_panel", read("ticket.php"))


if __name__ == "__main__":
    unittest.main()

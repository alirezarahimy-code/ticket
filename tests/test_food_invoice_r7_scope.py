"""Exercise the production invoice-food query with month boundary fixtures."""
from pathlib import Path
import re
import sqlite3


def test_only_ordered_foods_in_invoice_month():
    source = (Path(__file__).resolve().parents[1] / 'food-reconciliation.php').read_text()
    sql = re.search(r'prepare\("(SELECT DISTINCT c.id AS food_id,c.food_name,o.food_date FROM .*?)"\)', source)[1]
    with sqlite3.connect(':memory:') as db:
        db.executescript('''
            CREATE TABLE food_catalog (id INT, food_name TEXT);
            CREATE TABLE food_calendar (id INT, food_date TEXT);
            CREATE TABLE food_calendar_items (id INT, calendar_id INT, food_id INT, active INT);
            CREATE TABLE users (id INT);
            INSERT INTO users VALUES (1),(2);
            CREATE TABLE food_orders (food_date TEXT, calendar_item_id INT, status TEXT, employee_id INT);
            CREATE TABLE food_guest_requests (request_date TEXT, food_id INT, status TEXT);
            INSERT INTO food_catalog VALUES (1,'current calendar first day'),(2,'previous month'),
                (3,'current calendar last day'),(4,'next month'),(5,'current guest'),
                (6,'cancelled guest'),(7,'inactive calendar'),(8,'retained active order'),
                (9,'old guest'),(10,'catalog only');
            INSERT INTO food_calendar VALUES (1,'2026-09-23'),(2,'2026-09-22'),
                (3,'2026-10-22'),(4,'2026-10-23');
            INSERT INTO food_calendar_items VALUES (1,1,1,1),(2,2,2,1),(3,3,3,1),
                (4,4,4,1),(7,1,7,0),(8,1,8,0);
            INSERT INTO food_orders VALUES ('2026-09-23',1,'active',1),('2026-09-23',1,'active',2),('2026-09-24',8,'active',2),
                ('2026-09-22',2,'active',1),('2026-10-23',4,'active',1),('2026-10-22',3,'cancelled',1);
            INSERT INTO food_guest_requests VALUES ('2026-10-22',5,'active'),
                ('2026-10-22',6,'cancelled'),('2026-09-21',9,'active');
        ''')
        dates = ('2026-09-23','2026-10-22')
        rows = db.execute(sql, dates).fetchall()
        menu_sql = re.search(r'prepare\("(SELECT DISTINCT i.food_id,c.food_date FROM .*?)"\)', source)[1]
        menu = db.execute(menu_sql, dates).fetchall()
    assert sorted((row[0], row[2]) for row in rows) == [(1,'2026-09-23'),(8,'2026-09-24')]
    assert menu == [(1,'2026-09-23'),(3,'2026-10-22')]

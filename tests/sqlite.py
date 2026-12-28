"""SQL test double, only for the test runner's temporary database."""
import json, os, sqlite3, sys
from pathlib import Path
path = Path(os.environ["ROUNDCUBE_CONFIG_DIR"])/"fixture.sqlite"
assert path.parent.name.startswith('tmp.') and path.parent.parent == Path('/tmp')
db=sqlite3.connect(path, isolation_level=None)
db.row_factory=sqlite3.Row
db.executescript((Path(__file__).parent.parent/"migration-002.sql").read_text())
if not db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name='users'").fetchone()[0]:
    db.executescript("CREATE TABLE users(user_id INTEGER PRIMARY KEY, username TEXT, mail_host TEXT); INSERT INTO users VALUES (1,'pilot@example.test','127.0.0.1');")
    db.executescript(Path(__file__).with_name("fixture.sql").read_text())
for line in sys.stdin:
    query,args=json.loads(line)
    result=db.execute(query.replace('UTC_TIMESTAMP()', 'CURRENT_TIMESTAMP'),args)
    print(json.dumps([result.rowcount,[dict(r) for r in result]]),flush=True)

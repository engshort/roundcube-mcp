from email import policy, message_from_bytes
from pathlib import Path
from subprocess import check_output
import hashlib

import tempfile
tmp = tempfile.TemporaryDirectory()
p = Path(tmp.name)
check_output(['python3', 'pilot/make-invoice.py', str(p)])
msg = message_from_bytes((p/"bilagetest.eml").read_bytes(), policy=policy.default)
pdf = next(msg.iter_attachments()).get_payload(decode=True)
assert hashlib.sha256(pdf).hexdigest() in (p/"facit.txt").read_text()
for method in ('embedded','link','replay'):
    result=check_output(['php','-d','memory_limit=128M','tests/delivery.php',method],input=pdf)
    assert result == (b'' if method=='replay' else pdf), method
print('OK synthetic invoice via read_message, embedded, link, HTTP startup handler and rejected replay')

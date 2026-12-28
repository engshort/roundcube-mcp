"""Generate a self-contained synthetic EML, never deliver or access any user mail."""
import datetime, email.policy, email.utils, hashlib, secrets, zlib
from email.message import EmailMessage
from pathlib import Path

import sys
directory = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).parent
number = secrets.token_hex(4).upper()
amount = f"{100+secrets.randbelow(9500)},{secrets.randbelow(100):02} SEK"
due = (datetime.date.today()+datetime.timedelta(days=10+secrets.randbelow(30))).isoformat()
page = f"""BT
/F1 20 Tf 60 760 Td (TESTFAKTURA - EJ BETALNING) Tj
/F1 14 Tf 0 -62 Td (Roundcube MCP - syntetiskt testunderlag) Tj
0 -44 Td (Testnummer: {number}) Tj
0 -44 Td (Att betala: {amount}) Tj
0 -44 Td (Forfallodatum: {due}) Tj
0 -74 Td (Fiktiva uppgifter. Ska inte bokforas eller betalas.) Tj
ET
""".encode()
stream = zlib.compress(page)
objects = [
    b"<< /Type /Catalog /Pages 2 0 R >>",
    b"<< /Type /Pages /Count 1 /Kids [3 0 R] >>",
    b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
    b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    b"<< /Filter /FlateDecode /Length %d >>\nstream\n" % len(stream)+stream+b"\nendstream",
]
pdf = b"%PDF-1.4\n%\xe2\xe3\xcf\xd3\n"
offsets = []
for i,obj in enumerate(objects,1):
    offsets.append(len(pdf))
    pdf += b"%d 0 obj\n" % i+obj+b"\nendobj\n"
xref = len(pdf)
pdf += b"xref\n0 6\n0000000000 65535 f \n"+b"".join(b"%010d 00000 n \n" % p for p in offsets)
pdf += b"trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % xref
msg = EmailMessage(policy=email.policy.SMTP)
msg["From"] = "Roundcube MCP Test <fixture@example.invalid>"
msg["To"] = "Pilot <pilot@example.invalid>"
msg["Subject"] = "Roundcube MCP bilagetest"
msg["Message-ID"] = email.utils.make_msgid(domain="example.invalid")
msg["Date"] = email.utils.format_datetime(datetime.datetime.now(datetime.timezone.utc))
msg.set_content("Syntetiskt testmeddelande. Se bifogad PDF.")
msg.add_attachment(pdf,maintype="application",subtype="pdf",filename="testfaktura.pdf")
(directory/"bilagetest.eml").write_bytes(msg.as_bytes())
(directory/"facit.txt").write_text(f"Testnummer {number}\nBelopp {amount}\nFörfallodatum {due}\nSHA256 {hashlib.sha256(pdf).hexdigest()}\n")

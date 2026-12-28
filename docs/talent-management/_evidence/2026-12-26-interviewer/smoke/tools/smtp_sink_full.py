"""A tiny SMTP server that keeps every message it is given and delivers it nowhere. For tests of the REAL send path of the application against a mailbox that is not a mailbox.

    python smtp_sink.py <port> <out.jsonl>        listens on 127.0.0.1 ONLY (loopback: nothing outside this computer can reach it, and it reaches nothing)

It speaks enough SMTP for Symfony Mailer (EHLO, AUTH PLAIN / LOGIN with any credentials, MAIL FROM, RCPT TO, DATA, RSET, NOOP, QUIT) and appends one JSON line per accepted
message: envelope sender, recipients, the Subject header and the first 300 characters of the body. Stop it with Ctrl+C or by killing the process: a stopped sink refuses
connections, which is how a "mail server that does not accept the message" is simulated.
"""
import base64
import json
import socketserver
import sys
import time

PORT = int(sys.argv[1])
OUT = sys.argv[2]


class Handler(socketserver.StreamRequestHandler):
    def send(self, line):
        self.wfile.write((line + '\r\n').encode('utf-8'))
        self.wfile.flush()

    def readline(self):
        raw = self.rfile.readline()
        return raw.decode('utf-8', 'replace').rstrip('\r\n') if raw else None

    def handle(self):
        sender, recipients = '', []
        self.send('220 sink.local ESMTP test sink (keeps messages, delivers nothing)')
        while True:
            line = self.readline()
            if line is None:
                return
            word = line.upper()
            if word.startswith('EHLO') or word.startswith('HELO'):
                self.send('250-sink.local')
                self.send('250-AUTH PLAIN LOGIN')
                self.send('250 SIZE 10485760')
            elif word.startswith('AUTH PLAIN'):
                if len(line.split()) < 3:
                    self.send('334 ')
                    self.readline()
                self.send('235 2.7.0 Authentication successful')
            elif word.startswith('AUTH LOGIN'):
                self.send('334 ' + base64.b64encode(b'Username:').decode())
                self.readline()
                self.send('334 ' + base64.b64encode(b'Password:').decode())
                self.readline()
                self.send('235 2.7.0 Authentication successful')
            elif word.startswith('MAIL FROM'):
                sender = line[line.find(':') + 1:].strip()
                recipients = []
                self.send('250 2.1.0 OK')
            elif word.startswith('RCPT TO'):
                recipients.append(line[line.find(':') + 1:].strip())
                self.send('250 2.1.5 OK')
            elif word == 'DATA':
                self.send('354 End data with <CR><LF>.<CR><LF>')
                lines = []
                while True:
                    part = self.readline()
                    if part is None or part == '.':
                        break
                    lines.append(part[1:] if part.startswith('..') else part)
                head, _, body = '\n'.join(lines).partition('\n\n')
                subject = next((h[8:].strip() for h in head.split('\n') if h.lower().startswith('subject:')), '')
                with open(OUT, 'a', encoding='utf-8') as handle:
                    handle.write(json.dumps({'at': time.strftime('%H:%M:%S'), 'from': sender, 'to': recipients, 'subject': subject, 'raw': chr(10).join(lines)}, ensure_ascii=False) + '\n')
                self.send('250 2.0.0 Queued (kept by the sink, delivered nowhere)')
            elif word == 'RSET':
                sender, recipients = '', []
                self.send('250 2.0.0 OK')
            elif word == 'NOOP':
                self.send('250 2.0.0 OK')
            elif word == 'QUIT':
                self.send('221 2.0.0 Bye')
                return
            else:
                self.send('502 5.5.2 Command not recognised')


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


if __name__ == '__main__':
    with Server(('127.0.0.1', PORT), Handler) as server:
        print(f'sink listening on 127.0.0.1:{PORT}, writing to {OUT}', flush=True)
        server.serve_forever()

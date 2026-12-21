"""The WSGI fixture for MKB-R35 (PEP 3333): the same answers as tests/Fixtures/generic-app.php.
Run: python3 wsgi_app.py <port>  (the standard library's wsgiref server)."""
import sys
from wsgiref.simple_server import make_server


def app(environ, start_response):
    path = environ.get('PATH_INFO') or '/'
    if path == '/':
        start_response('200 OK', [('Content-Type', 'text/html'), ('Cache-Tag', 'wsgi-front'), ('Set-Cookie', 'app_session=abc; Path=/; HttpOnly')])
        return [b'<html><body><h1>WSGI app</h1></body></html>\n']
    if path == '/old':
        start_response('301 Moved Permanently', [('Location', '/')])
        return [b'']
    start_response('404 Not Found', [('Content-Type', 'text/plain')])
    return [b'not found\n']


if __name__ == '__main__':
    make_server('127.0.0.1', int(sys.argv[1]), app).serve_forever()

"""The ASGI fixture for MKB-R35 (ASGI 3.0): the same answers as tests/Fixtures/generic-app.php.
Run: uvicorn asgi_app:app --host 127.0.0.1 --port <port>"""


async def app(scope, receive, send):
    if scope['type'] != 'http':
        return
    path = scope.get('path') or '/'
    if path == '/':
        status, headers, body = 200, [(b'content-type', b'text/html'), (b'cache-tag', b'asgi-front'), (b'set-cookie', b'app_session=abc; Path=/; HttpOnly')], b'<html><body><h1>ASGI app</h1></body></html>\n'
    elif path == '/old':
        status, headers, body = 301, [(b'location', b'/')], b''
    else:
        status, headers, body = 404, [(b'content-type', b'text/plain')], b'not found\n'
    await send({'type': 'http.response.start', 'status': status, 'headers': headers})
    await send({'type': 'http.response.body', 'body': body})

# The Rack fixture for MKB-R35 (Rack 3): the same answers as tests/Fixtures/generic-app.php.
# Run: rackup config.ru -s webrick -o 127.0.0.1 -p <port>
run lambda { |env|
  case env['PATH_INFO']
  when '/', ''
    [200, { 'content-type' => 'text/html', 'cache-tag' => 'rack-front', 'set-cookie' => 'app_session=abc; Path=/; HttpOnly' }, ["<html><body><h1>Rack app</h1></body></html>\n"]]
  when '/old'
    [301, { 'location' => '/' }, ['']]
  else
    [404, { 'content-type' => 'text/plain' }, ["not found\n"]]
  end
}

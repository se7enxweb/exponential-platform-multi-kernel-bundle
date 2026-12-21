# R16, Ruby: the oauth2 gem (PKCE S256) with the ID token checked by the jwt gem against the
# provider's JWKS (signature, iss, aud, exp, nonce), then userinfo and refresh. Environment:
# GEM_HOME/GEM_PATH with oauth2 and jwt, MKB_ISSUER, MKB_CLIENT_ID, MKB_REDIRECT_URI,
# MKB_TARGET_ADMIN_PASSWORD_FILE (for browser.py).
require 'base64'
require 'digest'
require 'json'
require 'net/http'
require 'oauth2'
require 'jwt'
require 'securerandom'
issuer = ENV.fetch('MKB_ISSUER').chomp('/')
client_id = ENV.fetch('MKB_CLIENT_ID')
redirect = ENV.fetch('MKB_REDIRECT_URI', 'http://127.0.0.1:9999/oauth/callback')
conf = JSON.parse(Net::HTTP.get(URI(issuer + '/.well-known/openid-configuration')))
out = { 'library' => "oauth2 #{OAuth2::Version::VERSION}, jwt #{JWT.gem_version}", 'discovery' => conf['issuer'] == issuer }
client = OAuth2::Client.new(client_id, nil, authorize_url: conf['authorization_endpoint'], token_url: conf['token_endpoint'], auth_scheme: :request_body)
verifier = SecureRandom.urlsafe_base64(48)
challenge = Base64.urlsafe_encode64(Digest::SHA256.digest(verifier), padding: false)
nonce = SecureRandom.hex(12)
state = SecureRandom.hex(8)
url = client.auth_code.authorize_url(redirect_uri: redirect, scope: 'openid profile email', state: state, nonce: nonce, code_challenge: challenge, code_challenge_method: 'S256')
callback = `python3 #{File.join(__dir__, 'browser.py')} '#{url}'`.strip
params = URI.decode_www_form(URI(callback).query).to_h
out['state'] = params['state'] == state
token = client.auth_code.get_token(params['code'], redirect_uri: redirect, code_verifier: verifier, client_id: client_id)
id_token = token.params['id_token']
out['login'] = !token.token.to_s.empty? && !id_token.to_s.empty?
jwks = JWT::JWK::Set.new(JSON.parse(Net::HTTP.get(URI(conf['jwks_uri']))))
algs = conf['id_token_signing_alg_values_supported'] || ['RS256']
claims, header = JWT.decode(id_token, nil, true, algorithms: algs, jwks: jwks, iss: issuer, verify_iss: true, aud: client_id, verify_aud: true)
out['id_token'] = { 'alg' => header['alg'], 'nonce_ok' => claims['nonce'] == nonce }
info = JSON.parse(token.get(conf['userinfo_endpoint']).body)
out['userinfo'] = info['sub'] == claims['sub']
fresh = token.refresh!
out['refresh'] = fresh.token != token.token
out['pass'] = out.values_at('discovery', 'state', 'login', 'userinfo', 'refresh').all? && out['id_token']['nonce_ok']
puts JSON.generate(out)

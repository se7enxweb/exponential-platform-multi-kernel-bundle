# WP17 client-library run, Ruby: the oauth2 gem (PKCE parameters by hand, the gem does the token
# exchange and the refresh) against the throwaway Exponential on a throwaway test host.
require 'oauth2'
require 'json'
require 'net/http'
require 'securerandom'
require 'digest'
require 'base64'
require 'uri'

meta = JSON.parse(Net::HTTP.get(URI('http://127.0.0.1:8611/.well-known/oauth-authorization-server')))
client = OAuth2::Client.new('exp-mkb-test-shop', nil, authorize_url: meta['authorization_endpoint'], token_url: meta['token_endpoint'], auth_scheme: :request_body)
verifier = Base64.urlsafe_encode64(SecureRandom.random_bytes(32), padding: false)
challenge = Base64.urlsafe_encode64(Digest::SHA256.digest(verifier), padding: false)
state = SecureRandom.hex(16)
redirect = 'http://127.0.0.1:9999/oauth/callback'
url = client.auth_code.authorize_url(redirect_uri: redirect, state: state, code_challenge: challenge, code_challenge_method: 'S256')
callback = `python3 #{File.join(__dir__, 'browser.py')} '#{url}'`.strip
params = URI.decode_www_form(URI(callback).query).to_h
out = { 'library' => "oauth2 #{OAuth2::Version::VERSION}", 'state' => params['state'] == state }
token = client.auth_code.get_token(params['code'], redirect_uri: redirect, code_verifier: verifier)
out['login'] = !token.token.to_s.empty? && !token.refresh_token.to_s.empty?
first = token.refresh_token
fresh = token.refresh!
out['refresh'] = !fresh.token.to_s.empty? && fresh.token != token.token
out['rotation'] = !fresh.refresh_token.to_s.empty? && fresh.refresh_token != first
begin
  OAuth2::AccessToken.new(client, '', refresh_token: first).refresh!
  out['reuse_refused'] = false
rescue OAuth2::Error
  out['reuse_refused'] = true
end
puts JSON.generate(out)

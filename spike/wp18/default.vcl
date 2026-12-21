vcl 4.1;
# Throwaway Varnish for the WP18 purge check on a throwaway test host: caches the backend, purges by xkey.
import xkey;

backend default { .host = "127.0.0.1"; .port = "8621"; }

sub vcl_recv {
    if (req.method == "PURGE") {
        if (req.http.xkey-purge) {
            set req.http.n-gone = xkey.purge(req.http.xkey-purge);
            return (synth(200, "Invalidated " + req.http.n-gone + " objects"));
        }
        return (synth(400, "xkey-purge header missing"));
    }
}

sub vcl_backend_response { set beresp.ttl = 300s; }

sub vcl_deliver {
    if (obj.hits > 0) { set resp.http.X-Cache = "HIT"; } else { set resp.http.X-Cache = "MISS"; }
}

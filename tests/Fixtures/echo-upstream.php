<?php
// An upstream for the edge parity test: answers with its own name (MKB_UPSTREAM) in a header.
header('X-Upstream: ' . (getenv('MKB_UPSTREAM') ?: 'unknown'));
header('Content-Type: text/plain');
echo (getenv('MKB_UPSTREAM') ?: 'unknown'), ' ', $_SERVER['REQUEST_METHOD'], ' ', $_SERVER['REQUEST_URI'], "\n";

proxy_http_version 1.1;
proxy_set_header Connection "";
proxy_set_header Host $host;
# Only the reader's address (set from X-Real-IP above), never a value the client sent itself.
proxy_set_header X-Forwarded-For $remote_addr;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Request-ID $request_id_out;
proxy_read_timeout 60s;
add_header X-Content-Type-Options nosniff always;

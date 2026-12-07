# One replica of the store (the default).
backend store {
    .host = "store";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

sub store_init {
}

sub store_backend {
    set req.backend_hint = store;
}

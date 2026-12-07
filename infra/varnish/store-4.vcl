# 4 replicas of the store (compose profile replicas4), round robin.
import directors;

backend store {
    .host = "store";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

backend store_2 {
    .host = "store-2";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

backend store_3 {
    .host = "store-3";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

backend store_4 {
    .host = "store-4";
    .port = "3000";
    .first_byte_timeout = 15s;
    .between_bytes_timeout = 5s;
}

sub store_init {
    new stores = directors.round_robin();
    stores.add_backend(store);
    stores.add_backend(store_2);
    stores.add_backend(store_3);
    stores.add_backend(store_4);
}

sub store_backend {
    set req.backend_hint = stores.backend();
}

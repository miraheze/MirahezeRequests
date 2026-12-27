CREATE TABLE /*_*/localpermissions_requests (
  request_id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  request_actor BIGINT UNSIGNED NOT NULL,
  request_timestamp BLOB NOT NULL,
  request_wiki VARCHAR(64) NOT NULL,
  request_username VARCHAR(255) NOT NULL,
  request_action VARCHAR(255) NOT NULL,
  request_permissions BLOB NOT NULL,
  request_link VARCHAR(1024) DEFAULT NULL,
  request_reason BLOB NOT NULL,
  request_status VARCHAR(255) NOT NULL,
  request_completed_timestamp BLOB DEFAULT NULL,
  request_completed_actor BIGINT UNSIGNED DEFAULT NULL
);

CREATE INDEX localpermissions_request_actor_timestamp ON /*_*/localpermissions_requests (
  request_actor, request_timestamp
);

CREATE INDEX localpermissions_request_timestamp ON /*_*/localpermissions_requests (request_timestamp);

CREATE INDEX localpermissions_request_wiki ON /*_*/localpermissions_requests (request_wiki);

CREATE INDEX localpermissions_request_status ON /*_*/localpermissions_requests (request_status);


CREATE TABLE /*_*/localpermissions_request_comments (
  request_comment_id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  request_id BIGINT UNSIGNED NOT NULL,
  request_comment_actor BIGINT UNSIGNED NOT NULL,
  request_comment_timestamp BLOB NOT NULL,
  request_comment_text BLOB NOT NULL
);

CREATE INDEX localpermissions_request_comment_request_id ON /*_*/localpermissions_request_comments (request_id);

CREATE INDEX localpermissions_request_comment_timestamp ON /*_*/localpermissions_request_comments (request_comment_timestamp);

CREATE TABLE /*_*/localpermissions_requests (
  request_id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
  request_actor BIGINT UNSIGNED NOT NULL,
  request_timestamp BINARY(14) NOT NULL,
  request_wiki VARCHAR(64) NOT NULL,
  request_username VARCHAR(255) NOT NULL,
  request_action VARCHAR(255) NOT NULL,
  request_permissions BLOB NOT NULL,
  request_link VARCHAR(1024) DEFAULT NULL,
  request_reason BLOB NOT NULL,
  request_status VARCHAR(255) NOT NULL,
  request_completed_timestamp BINARY(14) DEFAULT NULL,
  request_completed_actor BIGINT UNSIGNED DEFAULT NULL,
  INDEX localpermissions_request_actor_timestamp (
    request_actor, request_timestamp
  ),
  INDEX localpermissions_request_timestamp (request_timestamp),
  INDEX localpermissions_request_wiki (request_wiki),
  INDEX localpermissions_request_status (request_status),
  PRIMARY KEY(request_id)
) /*$wgDBTableOptions*/;


CREATE TABLE /*_*/localpermissions_request_comments (
  request_comment_id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
  request_id BIGINT UNSIGNED NOT NULL,
  request_comment_actor BIGINT UNSIGNED NOT NULL,
  request_comment_timestamp BINARY(14) NOT NULL,
  request_comment_text BLOB NOT NULL,
  INDEX localpermissions_request_comment_request_id (request_id),
  INDEX localpermissions_request_comment_timestamp (request_comment_timestamp),
  PRIMARY KEY(request_comment_id)
) /*$wgDBTableOptions*/;

CREATE TABLE localpermissions_requests (
  request_id BIGSERIAL NOT NULL,
  request_actor BIGINT NOT NULL,
  request_timestamp TIMESTAMPTZ NOT NULL,
  request_wiki VARCHAR(64) NOT NULL,
  request_username VARCHAR(255) NOT NULL,
  request_action VARCHAR(255) NOT NULL,
  request_permissions TEXT NOT NULL,
  request_link VARCHAR(1024) DEFAULT NULL,
  request_reason TEXT NOT NULL,
  request_status VARCHAR(255) NOT NULL,
  request_completed_timestamp TIMESTAMPTZ DEFAULT NULL,
  request_completed_actor BIGINT DEFAULT NULL,
  PRIMARY KEY(request_id)
);

CREATE INDEX localpermissions_request_actor_timestamp ON localpermissions_requests (
  request_actor, request_timestamp
);

CREATE INDEX localpermissions_request_timestamp ON localpermissions_requests (request_timestamp);

CREATE INDEX localpermissions_request_wiki ON localpermissions_requests (request_wiki);

CREATE INDEX localpermissions_request_status ON localpermissions_requests (request_status);


CREATE TABLE localpermissions_request_comments (
  request_comment_id BIGSERIAL NOT NULL,
  request_id BIGINT NOT NULL,
  request_comment_actor BIGINT NOT NULL,
  request_comment_timestamp TIMESTAMPTZ NOT NULL,
  request_comment_text TEXT NOT NULL,
  PRIMARY KEY(request_comment_id)
);

CREATE INDEX localpermissions_request_comment_request_id ON localpermissions_request_comments (request_id);

CREATE INDEX localpermissions_request_comment_timestamp ON localpermissions_request_comments (request_comment_timestamp);

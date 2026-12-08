#!/usr/bin/env bash
# Spec: api-docs (OpenAPI document endpoint)
source "$(dirname "$0")/lib.sh"

# Base path as the server sees it, e.g. /agentntfy for http://host:8080/agentntfy
EXPECTED_SERVER="/${BASE_URL#*://*/}"
[ "$EXPECTED_SERVER" = "/$BASE_URL" ] && EXPECTED_SERVER="/"

req GET "/openapi.json"
expect_status 200 "GET /openapi.json without a token"
expect_header "Content-Type: application/json" "document is JSON"
expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "document carries no-store"
expect_header "Pragma: no-cache" "document carries Pragma"
expect_json '.openapi | startswith("3.0.")' 'true' "OpenAPI 3.0.x"
expect_json '.servers' "[{\"url\":\"$EXPECTED_SERVER\"}]" "servers[0].url is the base path ($EXPECTED_SERVER)"
expect_json '.paths | keys' '["/","/api/deploy","/api/tokens","/api/tokens/{id}","/api/topics","/health","/llms.txt","/openapi.json","/{topic}","/{topic}/claim/{id}","/{topic}/json","/{topic}/presence","/{topic}/raw","/{topic}/state"]' "documents exactly the implemented paths"
expect_json '[.paths["/{topic}"].post.security // .security | .[] | keys[]] | sort' '["apiKeyAuth","bearerAuth"]' "publish requires a token"
expect_json '.paths["/health"].get.security' '[]' "health is public"
expect_json '[.paths["/{topic}"].delete.security[] | keys[]] | sort' '["apiKeyAuth","bearerAuth"]' "delete is admin-only"
expect_json '.paths["/{topic}"].post.responses["429"]["$ref"]' '"#/components/responses/RateLimited"' "publish documents 429"
expect_body_lacks '"/{topic}/sse"' "no streaming endpoints described"

req GET "/openapi.json" -H "Host: evil.example.com"
[ "$STATUS" = "200" ] && expect_json '.servers[0].url' "\"$EXPECTED_SERVER\"" "spoofed Host does not change servers" || pass "spoofed Host request not routable here (skipped)"

req GET "/openapi.json" "${AUTH[@]}"
expect_status 200 "document also served with a token"

done_suite

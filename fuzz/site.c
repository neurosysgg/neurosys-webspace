/* A request as a stranger sends it, through c-serve's framing and parser to
 * this app's routes, as its host/main.c dispatches them: never a 500, and
 * nothing of the request's splits or makes a header line. Built by the
 * Makefile beside this directory; its seeds are in seeds/site/. */
#include "fuzz.h"

#include "app.h"
#include "httpd.h"

extern const CSERVE_APP cserve_app_neurosys;

/* the PBKDF2 itself left out: 600 000 rounds a run, and nothing of a stranger's
 * in it but its length */
int __wrap_cserve_password_matches(const char *digest, const char *password,
                                   size_t len);
int __wrap_cserve_password_matches(const char *digest, const char *password,
                                   size_t len) {
  FUZZ_CHECK(digest && strlen(password) == len, "password length");
  return 0;
}

static void answer(const CSERVE_HTTPD_REQ *req, CSERVE_HTTPD_REPLY *reply) {
  const CSERVE_APP *app = &cserve_app_neurosys;
  CSERVE_ROUTE_MATCH match;
  unsigned allow = 0;
  int i = cserve_route_find(app->routes, app->nroutes, req, &match, &allow);
  if (i >= 0) {
    app->routes[i].fn(req, NULL, &match, reply);
  } else if (allow) {
    app->refuse(req, NULL, allow, reply);
  } else {
    app->not_found(req, NULL, reply);
  }
}

int LLVMFuzzerTestOneInput(const uint8_t *data, size_t size) {
  static int ready;
  char err[256];
  if (!ready) {
    CSERVE_APP_ENV env = {.root = "/", .data = NULL, .tarpit = NULL};
    FUZZ_CHECK(cserve_app_neurosys.init(&env, err, sizeof err) == 0, "init: %s",
               err);
    ready = 1;
  }
  char *in = malloc(size + 1);
  char *out = malloc(CSERVE_HTTPD_HEAD_MAX);
  memcpy(in, data, size);
  CSERVE_HTTPD_FRAME frame = {0};
  int status = 0;
  if (cserve_httpd_frame(&frame, in, size, out, CSERVE_HTTPD_HEAD_MAX, &status,
                         err, sizeof err) == 1) {
    CSERVE_HTTPD_REQ *req = calloc(1, sizeof *req);
    if (cserve_httpd_parse(out, req, err, sizeof err) == 0) {
      req->peer = "192.0.2.7";
      req->peer_family = 4;
      req->peer_net[0] = 192;
      req->tls = 1;
      CSERVE_HTTPD_REPLY *reply = calloc(1, sizeof *reply);
      answer(req, reply);
      FUZZ_CHECK(reply->status >= 200 && reply->status < 600, "status %d",
                 reply->status);
      FUZZ_CHECK(reply->status != 500, "a 500 for %s %s", req->method,
                 req->target);
      char head[16384];
      int chunked = 0;
      int body = 0;
      int n = cserve_httpd_head(NULL, req, reply, 1, head, sizeof head,
                                &chunked, &body);
      FUZZ_CHECK(n > 0, "a head that doesn't fit");
      /* nothing of the request's makes a header line, or splits one */
      int line = 0;
      for (char *at = head; at < head + n;) {
        char *end = memmem(at, (size_t)(head + n - at), "\r\n", 2);
        FUZZ_CHECK(end, "a header line without its end");
        size_t len = (size_t)(end - at);
        FUZZ_CHECK(!memchr(at, '\r', len) && !memchr(at, '\n', len) &&
                       !memchr(at, 0, len),
                   "a bare CR, LF or NUL in the head");
        if (line++ && len) {
          FUZZ_CHECK(memchr(at, ':', len), "a header line without a name");
        }
        FUZZ_CHECK(len || end + 2 == head + n, "the head ends early");
        at = end + 2;
      }
      if (reply->body && reply->len && !reply->pull) {
        volatile char last = reply->body[reply->len - 1];
        (void)last;
      }
      cserve_httpd_release(reply);
      free(reply);
    }
    free(req);
  }
  free(out);
  free(in);
  return 0;
}

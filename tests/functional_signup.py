#!/usr/bin/env python3
"""Functional signup test against a running stack (issue #5).

Follows the real user flow: homepage -> signup link as generated ->
parse the form action and hidden CSRF field -> submit a synthetic
account -> assert the redirect to the upload page and an authenticated
dashboard. Synthetic data only; never a real statement or credential.
"""
import http.cookiejar
import sys
import time
import urllib.parse
import urllib.request
from html.parser import HTMLParser


class Page(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []
        self.forms = []
        self._form = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "a" and a.get("href"):
            self.links.append(a["href"])
        elif tag == "form":
            self._form = {"action": a.get("action", ""), "method": a.get("method", "get"), "inputs": {}}
            self.forms.append(self._form)
        elif tag == "input" and self._form is not None and a.get("name"):
            self._form["inputs"][a["name"]] = a.get("value", "")

    def handle_endtag(self, tag):
        if tag == "form":
            self._form = None


def main(base):
    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

    def fetch(url, data=None):
        req = urllib.request.Request(url, data=data)
        with opener.open(req, timeout=30) as resp:
            return resp.geturl(), resp.read().decode("utf-8", "replace")

    _, home = fetch(base + "/")
    page = Page(); page.feed(home)
    signup = next((urllib.parse.urljoin(base + "/", h) for h in page.links if "signup" in h), None)
    assert signup, "homepage has no signup link"

    url, html = fetch(signup)
    assert "Internal Error" not in html, "signup page is an Internal Error"
    page = Page(); page.feed(html)
    form = next((f for f in page.forms if "password_confirm" in f["inputs"]), None)
    assert form, "no signup form with password_confirm"
    assert form["method"].lower() == "post", form["method"]
    assert "_csrfToken" in form["inputs"], "signup form has no CSRF token"

    email = f"ci-signup-{int(time.time())}@example.test"
    data = dict(form["inputs"])
    data.update({"email": email, "password": "secret-pass-1", "password_confirm": "secret-pass-1"})
    action = urllib.parse.urljoin(url, form["action"] or url)
    final, html = fetch(action, urllib.parse.urlencode(data).encode())
    assert "Internal Error" not in html, "signup submission is an Internal Error"
    assert "/uploads/new" in final, f"expected redirect to /uploads/new, got {final}"

    final, html = fetch(base + "/dashboard")
    assert "/login" not in final, "dashboard bounced to login after signup"
    assert "Internal Error" not in html
    print(f"functional signup OK ({email})")


if __name__ == "__main__":
    main(sys.argv[1].rstrip("/") if len(sys.argv) > 1 else "http://localhost")

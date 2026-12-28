#!/usr/bin/env python3
"""Staging acceptance rehearsal for M2.2 (PR #4 review, items 4-5).

Non-destructive: exercises the documented manual checklist over HTTP
against any shared-hosting-style deployment of this repo (default
http://localhost:8088). Verifies: full ten-question round, wrong-answer
feedback, reload/resume (fresh session, same guest cookie), session loss
with the guest cookie retained, two-tab behaviour, and the cutover
self-heal check (no legacy active rounds rendered). Prints PASS/FAIL per
check; exit code 1 on any failure.

Usage: python3 scripts/staging-acceptance.py [base_url]
"""
import http.cookiejar
import json
import re
import sys
import urllib.request

BASE = (sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8088").rstrip("/")
PASS, FAIL = [], []


def check(name, ok, detail=""):
    (PASS if ok else FAIL).append(name)
    print(("PASS: " if ok else "FAIL: ") + name + (f" -> {detail}" if detail else ""))


class Browser:
    """One browser: one cookie jar (PHP session + mm_guest)."""

    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar))

    def get(self, path):
        with self.opener.open(BASE + path) as r:
            return r.status, r.read().decode()

    def get_json(self, path):
        return json.loads(self.get(path)[1])

    def post(self, path, payload, token=None):
        req = urllib.request.Request(
            BASE + path, data=json.dumps(payload).encode(),
            headers={"Content-Type": "application/json",
                     "X-CSRF-Token": token or ""})
        try:
            with self.opener.open(req) as r:
                return r.status, json.loads(r.read().decode())
        except urllib.error.HTTPError as e:
            body = e.read().decode()
            try:
                return e.code, json.loads(body)
            except json.JSONDecodeError:
                return e.code, {"raw": body}

    def token(self):
        _, html = self.get("/")
        m = re.search(r'name="csrf-token" content="([0-9a-f]+)"', html)
        return m.group(1) if m else None

    def guest_cookie(self):
        for c in self.jar:
            if c.name == "mm_guest":
                return c.value
        return None

    def fresh_session(self):
        """New browser sharing ONLY the guest cookie (session loss case)."""
        b = Browser()
        for c in self.jar:
            if c.name == "mm_guest":
                b.jar.set_cookie(http.cookiejar.Cookie(
                    0, "mm_guest", c.value, None, False, c.domain, c.domain_specified,
                    c.domain_initial_dot, c.path, c.path_specified, c.secure,
                    c.expires if c.expires else None, False, None, None, {}))
        return b


def solve(question):
    m = re.match(r"(-?\d+)\s*([+\-×÷])\s*(-?\d+)", question["expression"])
    a, op, b = int(m.group(1)), m.group(2), int(m.group(3))
    return {"+": a + b, "-": a - b, "×": a * b, "÷": a // b}[op]


def play(b, wrong_at=()):
    """Play one full round; returns (correct_count, final_state)."""
    token = b.token()
    status, data = b.post("/api.php?action=start",
                         {"skill": "addition", "difficulty": "starter"}, token)
    check("start returns 200 with question identity", status == 200
          and isinstance(data["game"]["question"].get("id"), str),
          f"status={status}")
    correct = 0
    for i in range(1, 11):
        game = data["game"]
        qid = game["question"]["id"]
        value = solve(game["question"])
        submitted = value + 1 if i in wrong_at else value
        status, data = b.post("/api.php?action=answer",
                             {"question_id": qid, "answer": submitted}, token)
        if status != 200:
            check(f"answer {i} accepted", False, f"status={status} body={data}")
            return 0, None
        if submitted == value:
            correct += 1
        if i == 1:
            check("wrong-answer feedback reveals the correct answer",
                  "answer" in data["game"]["feedback"],
                  str(data["game"]["feedback"]))
        if i < 10:
            status, data = b.post("/api.php?action=next",
                                  {"question_id": qid}, token)
            check(f"next to question {i+1}", status == 200
                  and data["game"]["number"] == i + 1, f"status={status}")
    check("round completes with correct count", data["game"]["status"] == "completed"
          and data["game"]["correct"] == 10 - len(wrong_at),
          f"correct={data['game']['correct']}")
    return data["game"]["correct"], data


def main():
    # 1. Full ten-question round with two wrong answers.
    b = Browser()
    correct, _ = play(b, wrong_at=(1, 5))
    check("stats recorded", b.get_json("/api.php?action=state")["stats"]["correct"] >= correct)

    # 2. Reload/resume mid-round: fresh page load, same browser.
    b2 = Browser()
    play_until = None
    token = b2.token()
    b2.post("/api.php?action=start", {"skill": "addition", "difficulty": "starter"}, token)
    data = b2.get_json("/api.php?action=state")
    qid = data["game"]["question"]["id"]
    b2.post("/api.php?action=answer", {"question_id": qid, "answer": solve(data["game"]["question"])}, token)
    reloaded = b2.get_json("/api.php?action=state")
    check("reload resumes the same answered question",
          reloaded["game"]["answered"] and reloaded["game"]["question"]["id"] == qid)

    # 3. Session loss with the guest cookie retained: new session jar.
    fresh = b2.fresh_session()
    resumed = fresh.get_json("/api.php?action=state")
    check("session-loss resume (guest cookie only)",
          resumed["game"] is not None and resumed["game"]["question"]["id"] == qid
          and resumed["game"]["answered"],
          f"n={resumed['game']['number']}")
    # Continue in the new session with a fresh CSRF token.
    tok2 = fresh.token()
    st, nxt = fresh.post("/api.php?action=next", {"question_id": qid}, tok2)
    check("continued round in the new session", st == 200 and nxt["game"]["number"] == 2, f"status={st}")

    # 4. Two tabs: same guest, two sessions — one round, no double score.
    tab_a = Browser()
    tok_a = tab_a.token()
    _, start = tab_a.post("/api.php?action=start", {"skill": "addition", "difficulty": "starter"}, tok_a)
    qid = start["game"]["question"]["id"]
    value = solve(start["game"]["question"])
    tab_b = tab_a.fresh_session()
    seen = tab_b.get_json("/api.php?action=state")
    check("tab B sees the same round", seen["game"]["question"]["id"] == qid)
    tok_b = tab_b.token()
    st, by_b = tab_b.post("/api.php?action=answer", {"question_id": qid, "answer": value}, tok_b)
    check("tab B answers", st == 200 and by_b["game"]["correct"] == 1)
    st, by_a = tab_a.post("/api.php?action=answer", {"question_id": qid, "answer": value}, tok_a)
    check("tab A identical answer is a 200 recovery (no double score)",
          st == 200 and by_a["game"]["correct"] == 1, f"status={st}")
    tab_b.post("/api.php?action=next", {"question_id": qid}, tok_b)
    st, _ = tab_a.post("/api.php?action=answer", {"question_id": qid, "answer": value}, tok_a)
    check("stale tab A answer after B advanced is 409", st == 409, f"status={st}")

    # 5. Cutover self-heal check: no active game is ever served without
    # its persisted question (question:null must not appear).
    payload = tab_a.get_json("/api.php?action=state")
    check("no question:null served for an active game",
         not (payload["game"] and payload["game"]["status"] == "active"
              and payload["game"]["question"] is None))

    print(f"\n{len(PASS)} passed, {len(FAIL)} failed")
    sys.exit(1 if FAIL else 0)


if __name__ == "__main__":
    main()

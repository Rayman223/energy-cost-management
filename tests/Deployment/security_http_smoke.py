"""Run the account and HTTP controls against the disposable recipe documented in app/docs.

The fixture creates accounts and readings. Use a fresh recipe database for each run.
"""

import argparse
from copy import copy
from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime
from http.cookiejar import CookieJar
import json
from pathlib import Path
import re
import ssl
import subprocess
from urllib.error import HTTPError
from urllib.parse import urlencode, urljoin, urlsplit
from urllib.request import (
    build_opener, HTTPCookieProcessor, HTTPRedirectHandler, HTTPSHandler, ProxyHandler, Request,
)

from security_oidc import provider

CSRF_ERROR = b"Invalid request (missing or expired CSRF token)"
ENERGIES = ("electricity", "gas", "water", "battery")


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Browser:
    def __init__(self, origin, context):
        self.origin = origin
        self.cookies = CookieJar()
        self.opener = build_opener(
            ProxyHandler({}), NoRedirect(), HTTPSHandler(context=context),
            HTTPCookieProcessor(self.cookies),
        )

    def request(self, path, status, *, data=None, headers=None):
        request = Request(urljoin(self.origin, path), data=data, headers=headers or {})
        try:
            response = self.opener.open(request, timeout=10)
        except HTTPError as error:
            response = error
        with response:
            assert response.status == status, (path.split("?")[0], response.status, status)
            return response.headers, response.read()

    def form(self, path, fields, status=200):
        return self.request(path, status, data=urlencode(fields).encode(), headers={
            "Content-Type": "application/x-www-form-urlencoded",
        })

    def api(self, action, status=200, *, query=None, data=None, headers=None):
        params = urlencode({"action": action, **(query or {})})
        return json.loads(self.request("/api?" + params, status, data=data, headers=headers)[1])

    def post(self, action, payload, status=200):
        return self.api(action, status, data=json.dumps(payload).encode(),
                        headers={"Content-Type": "application/json; charset=utf-8"})

    def csrf(self, path="/account"):
        _, page = self.request(path, 200)
        return re.search(rb'name="_csrf"\s+value="([^"]+)"', page).group(1).decode()

    def export(self, query=""):
        payload = json.loads(self.request("/account?export=1" + query, 200)[1])
        payload.pop("exported_at")
        return payload


def cookie_attributes(headers, name):
    cookie = next(value for value in headers.get_all("Set-Cookie", []) if value.startswith(name + "="))
    return dict((key.strip().lower(), value) for key, _, value in (
        part.strip().partition("=") for part in cookie.split(";")[1:]
    ))


def login(browser, issuer, subject, remember=False):
    headers, page = browser.request("/login?lang=en", 200)
    assert headers["Strict-Transport-Security"] == "max-age=31536000; includeSubDomains"
    session = cookie_attributes(headers, "PHPSESSID")
    assert {"secure", "httponly", "samesite"}.issubset(session)
    assert session["samesite"].lower() == "lax" and session["path"] == "/"
    assert "expires" not in session and "max-age" not in session

    fields = {"provider": "recipe", "remember_login": "1" if remember else "0"}
    rejected, _ = browser.form("/auth/login", fields, 303)
    assert urlsplit(rejected["Location"]).path == "/login"
    fields["_csrf"] = re.search(rb'name="_csrf"\s+value="([^"]+)"', page).group(1).decode()
    _, handoff = browser.form("/auth/login", fields)
    begin = re.search(rb'content="0;url=([^"]+)"', handoff).group(1).decode()
    redirect, _ = browser.request(begin, 302)
    assert redirect["Location"].startswith(issuer + "/authorize?")
    authorize, _ = browser.request(redirect["Location"], 302, headers={"X-Recipe-Subject": subject})
    assert authorize["Location"].startswith(browser.origin + "/auth/login?")
    callback_started = int(datetime.now(timezone.utc).timestamp())
    callback, _ = browser.request(authorize["Location"], 302)
    callback_finished = int(datetime.now(timezone.utc).timestamp())
    cookie_names = {cookie.name for cookie in browser.cookies}
    assert "PHPSESSID" in cookie_names
    assert ("energy_remember_login" in cookie_names) == remember
    if remember:
        remembered = cookie_attributes(callback, "energy_remember_login")
        assert {"secure", "httponly", "samesite", "expires"}.issubset(remembered)
        assert remembered["samesite"].lower() == "lax" and remembered["path"] == "/"
        lifetime = 30 * 24 * 60 * 60
        expires = int(parsedate_to_datetime(remembered["expires"]).timestamp())
        assert callback_started + lifetime <= expires <= callback_finished + lifetime
        assert expires - callback_finished <= int(remembered["max-age"]) <= lifetime
    assert browser.export()["user"]["oidc_sub"] == subject


def selector(fixture, energy):
    return {"battery_id": fixture["battery"]} if energy == "battery" else {
        "meter_id": fixture["meters"][energy],
    }


def reading(energy, date, value, *, manual=False):
    timestamp = date.isoformat()
    if energy == "battery":
        return {("reading_at" if manual else "timestamp"): timestamp, "charge": value}
    if energy == "electricity":
        return {("reading_at" if manual else "timestamp"): timestamp, "import_t1": value}
    return {"reading_at": timestamp, "counter_m3": value}


def ingest(machine, fixture, energy, readings, *, batch=True):
    payload = {"readings": readings} if batch else readings[0]
    headers = {"Authorization": "Bearer " + fixture["token"]["token"]}
    if batch:
        headers["Content-Type"] = "application/json"
    response = machine.api(f"ingest_{energy}", data=json.dumps({
        **selector(fixture, energy), **payload,
    }).encode(), headers=headers)
    assert response["ok"] and response["received"] == len(readings) == response["inserted"], energy


def check_bearer(machine, member, peer, own, other, start):
    for fixture, base in ((own, 10), (other, 100)):
        for energy in ENERGIES:
            ingest(machine, fixture, energy, [reading(energy, start, base)], batch=False)
            ingest(machine, fixture, energy, [
                reading(energy, start + timedelta(days=1), base + 1),
                reading(energy, start + timedelta(days=2), base + 2),
            ])

    before = (member.export(), peer.export())
    for export, fixture, base in zip(before, (own, other), (10, 100)):
        expected = [base, base + 1, base + 2]
        assert [row["meter_id"] for row in export["meter_readings"]] == [fixture["meters"]["electricity"]] * 3
        assert [float(row["index_value"]) for row in export["meter_readings"]] == expected
        assert len(export["utility_readings"]) == 6
        for energy in ("gas", "water"):
            rows = [row for row in export["utility_readings"] if row["energy_type"] == energy]
            assert [row["meter_id"] for row in rows] == [fixture["meters"][energy]] * 3
            assert [float(row["counter_m3"]) for row in rows] == expected
        assert [row["battery_id"] for row in export["battery_readings"]] == [fixture["battery"]] * 3
        assert [float(row["charge_index_kwh"]) for row in export["battery_readings"]] == expected

    bearer = {"Authorization": "Bearer " + own["token"]["token"], "Content-Type": "application/json"}
    machine.request("/account", 302, headers=bearer)
    for action in (
        "today", "monthly_delta", "chart_data", "gas_history", "water_history", "electricity_history",
        "gas_monthly_series", "water_monthly_series", "electricity_monthly_series", "battery_history",
        "month_cost", "cost_estimate", "gas_cost", "gas_month_cost", "water_month_cost",
        "annual_consumption", "tariffs",
    ):
        assert machine.api(action, 405, headers=bearer)["ok"] is False
    for action in (
        "electricity_entry", "gas_entry", "water_entry", "battery_entry", "save_tariff",
        "delete_gas_reading", "delete_water_reading", "delete_electricity_reading",
        "delete_gas_all", "delete_water_all", "delete_electricity_all", "delete_electricity_meter",
        "delete_battery_reading", "delete_battery_readings_all",
    ):
        assert machine.api(action, 400, headers=bearer, data=b"{}")["ok"] is False
    for energy in ENERGIES:
        denied = machine.api(f"ingest_{energy}", 422, headers=bearer, data=json.dumps({
            **selector(other, energy), **reading(energy, start + timedelta(days=3), 110),
        }).encode())
        assert denied["ok"] is False

    before[0].pop("api_tokens")
    after = member.export()
    after.pop("api_tokens")
    assert (after, peer.export()) == before

    for headers in ({}, {"Authorization": "Bearer mec_invalid"}):
        assert machine.api("ingest_gas", 401, headers=headers, data=b"{}")["ok"] is False
    member.form("/account", {
        "action": "token_revoke", "_csrf": member.csrf(), "token_id": own["token"]["id"],
    })
    assert member.export()["api_tokens"][0]["revoked_at"] is not None
    assert machine.api("ingest_gas", 401, headers=bearer, data=b"{}")["ok"] is False


def check_readings(member, peer, own, other, start):
    before = (member.export(), peer.export())
    for energy in ENERGIES:
        action = f"{energy}_history"
        assert member.api(action, query=selector(own, energy))["total"] == 3, energy
        assert member.api(action, 422, query=selector(other, energy))["ok"] is False, energy
        payload = reading(energy, start + timedelta(days=3), 15, manual=True)
        assert member.post(f"{energy}_entry", {**selector(other, energy), **payload}, 422)["ok"] is False
    assert (member.export(), peer.export()) == before

    for energy in ENERGIES:
        action = f"{energy}_history"
        payload = reading(energy, start + timedelta(days=3), 15, manual=True)
        assert member.post(f"{energy}_entry", {**selector(own, energy), **payload})["ok"] is True
        assert member.api(action, query=selector(own, energy))["total"] == 4, energy

    exports = (member.export(), peer.export())
    assert exports[1] == before[1]
    for energy in ENERGIES:
        if energy == "electricity":
            target = {"reading_at": start.isoformat()}
        else:
            rows = peer.api(f"{energy}_history", query=selector(other, energy))["items"]
            target = {"id": rows[0]["id"]}
        assert member.post(f"delete_{energy}_reading", {
            **selector(other, energy), **target,
        }, 422)["ok"] is False
        if energy != "electricity":
            assert member.post(f"delete_{energy}_reading", {
                **selector(own, energy), **target,
            })["deleted"] == 0
    assert (member.export(), peer.export()) == exports
    assert member.post("delete_electricity_reading", {
        **selector(own, "electricity"), "reading_at": start.isoformat(),
    })["deleted"] == 1
    assert member.api("electricity_history", query=selector(own, "electricity"))["total"] == 3
    assert peer.export() == exports[1]


def check_forms(member, peer, admin, own, other):
    csrf = member.csrf()
    stable = (member.export(), peer.export())
    for path, target, error in (
        ("/meters", {"meter_id": other["meters"]["electricity"]}, b"Meter not found."),
        ("/batteries", {"battery_id": other["battery"]}, b"Battery not found."),
        ("/tariffs", {"grid_id": other["tariff"]}, b"Tarif introuvable."),
        ("/account", {"token_id": other["token"]["id"]}, b"Token not found or already revoked."),
    ):
        action = "token_revoke" if path == "/account" else "delete"
        _, page = member.form(path, {"_csrf": csrf, "action": action, **target})
        assert error in page, path
        if path != "/account":
            _, page = member.request(path + "?edit=" + str(next(iter(target.values()))), 200)
            assert b"recipe-b" not in page, path
    assert (member.export(), peer.export()) == stable
    assert member.export("&user_id=" + str(other["id"])) == stable[0]
    tariff_names = {row["name"] for row in member.api("tariffs")["electricity"]}
    assert "recipe-a tariff" in tariff_names and "recipe-b tariff" not in tariff_names

    member_fields = {
        "/account": {"action": "save_profile", "country": "FR", "timezone": "Europe/Paris", "currency": "EUR"},
        "/meters": {"action": "save", "meter_id": own["meters"]["gas"], "label": "Recipe gas updated"},
        "/batteries": {"action": "save", "battery_id": own["battery"], "brand": "Recipe",
                       "model": "Recipe battery updated", "commissioned_on": "2025-01-01",
                       "capacity_kwh": "11", "pv_charge_share": "100", "discharge_profile": "import_mix"},
        "/tariffs": {"action": "close", "grid_id": own["tariff"], "valid_to_close": "2030-01-01"},
        "/advances": {"action": "save", "energy_type": "gas", "amount_monthly": 10,
                      "valid_from": "2025-01-01"},
        "/reconciliation": {"action": "save", "period": "2025-06", "amount_ttc": 120,
                            "note": "Recipe invoice note"},
    }
    admin_fields = {
        "/admin": {"action": "set_role", "role": "admin", "user_id": own["id"]},
        "/admin/load-profiles": {},
    }
    for browser, forms in ((member, member_fields), (admin, admin_fields)):
        for path, fields in forms.items():
            for wrong_token in ({}, {"_csrf": peer.csrf()}):
                _, page = browser.form(path, {**fields, **wrong_token})
                assert CSRF_ERROR in page, path
    for wrong_token in ({}, {"_csrf": peer.csrf()}):
        member.form("/support/visibility", {"public_opt_in": "1", **wrong_token}, 403)
        member.form("/auth/logout", wrong_token, 303)
    for path, target, error in (
        ("/meters", {"meter_id": other["meters"]["gas"]}, b"Meter not found."),
        ("/batteries", {"battery_id": other["battery"]}, b"Battery not found."),
        ("/tariffs", {"grid_id": other["tariff"]}, b"Tarif introuvable."),
    ):
        _, page = member.form(path, {"_csrf": csrf, **member_fields[path], **target})
        assert error in page, path
    assert (member.export(), peer.export()) == stable
    assert b"Recipe invoice note" not in member.request("/reconciliation", 200)[1]

    for path, fields in member_fields.items():
        _, page = member.form(path, {"_csrf": csrf, **fields})
        if path == "/batteries":
            assert b'data-timezone="Europe/Paris"' in page
    member.form("/support/visibility", {"_csrf": csrf, "public_opt_in": "1"}, 303)
    result = member.export()
    assert result["profile"]["country"] == "FR"
    assert any(row["label"] == "Recipe gas updated" for row in result["meters"])
    assert result["batteries"][0]["model"] == "Recipe battery updated"
    assert result["tariff_grids"][0]["valid_to"] == "2030-01-01"
    assert len(result["energy_advances"]) == 1
    assert b"Recipe invoice note" in member.request("/reconciliation", 200)[1]
    assert int(result["support"][0]["public_opt_in"]) == 1
    member.form("/admin", {"_csrf": csrf, **admin_fields["/admin"]}, 403)
    assert member.export()["user"]["role"] == "user" and peer.export() == stable[1]


def check_session_api(member):
    before = member.export()
    payload = json.dumps({"country": "BE"}).encode()
    for media_type in ("text/plain", "application/jsonp"):
        response = member.api("save_tariff", 415, data=payload, headers={"Content-Type": media_type})
        assert response["ok"] is False
    assert member.export() == before


def check_bulk_deletions(member, peer, own, other):
    before = (member.export(), peer.export())
    bulk_actions = (
        ("delete_gas_all", "gas"),
        ("delete_water_all", "water"),
        ("delete_electricity_all", "electricity"),
        ("delete_battery_readings_all", "battery"),
    )
    for action, energy in bulk_actions:
        assert member.post(action, selector(other, energy), 422)["ok"] is False
    assert member.post("delete_electricity_meter", selector(other, "electricity"), 422)["ok"] is False
    assert (member.export(), peer.export()) == before

    for action, energy in bulk_actions:
        assert member.post(action, selector(own, energy))["deleted"] > 0
        assert member.api(f"{energy}_history", query=selector(own, energy))["total"] == 0

    assert member.post("delete_electricity_meter", selector(own, "electricity"))["deleted"] == 1
    assert own["meters"]["electricity"] not in {row["id"] for row in member.export()["meters"]}
    assert peer.export() == before[1]


def check_remembered(member, separate_browser):
    member.cookies.clear("127.0.0.1", "/", "PHPSESSID")
    assert member.export()["user"]["oidc_sub"] == "recipe-a"
    remembered = next(cookie for cookie in member.cookies if cookie.name == "energy_remember_login")
    separate_browser.cookies.set_cookie(copy(remembered))
    headers, _ = member.form("/auth/logout", {"_csrf": member.csrf()}, 303)
    attributes = cookie_attributes(headers, "energy_remember_login")
    assert attributes["max-age"] == "0"
    member.request("/account", 302)
    separate_browser.request("/account", 302)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--origin", default="https://127.0.0.1:18443")
    parser.add_argument("--http-origin", default="http://127.0.0.1:18080")
    parser.add_argument("--backend-origin", default="http://127.0.0.1:18082")
    parser.add_argument("--oidc-port", default=18091, type=int)
    parser.add_argument("--ca-cert", required=True, type=Path)
    args = parser.parse_args()
    if not __debug__:
        parser.error("The recipe requires Python assertions. Remove -O or PYTHONOPTIMIZE.")
    for origin, scheme in (
        (args.origin, "https"), (args.http_origin, "http"), (args.backend_origin, "http"),
    ):
        url = urlsplit(origin)
        if url.scheme != scheme or url.hostname != "127.0.0.1" or url.path or url.query:
            parser.error("Use an isolated origin on 127.0.0.1.")

    context = ssl.create_default_context(cafile=args.ca_cert)
    member, peer, admin, machine = [Browser(args.origin, context) for _ in range(4)]
    headers, _ = machine.request(args.http_origin + "/login", 308)
    assert headers["Location"] == args.origin + "/login"
    assert "Strict-Transport-Security" not in headers
    backend = Browser(args.backend_origin, context)
    headers, _ = backend.request("/login", 200)
    assert "Strict-Transport-Security" not in headers
    assert "secure" not in cookie_attributes(headers, "PHPSESSID")

    start = datetime.now(timezone.utc).replace(hour=10, minute=0, second=0, microsecond=0) - timedelta(days=10)
    with provider(args.oidc_port, args.origin + "/auth/login") as issuer:
        fixture = json.loads(subprocess.check_output(
            ["php", Path(__file__).with_name("security_fixture.php")],
        ))
        login(admin, issuer, "recipe-admin")
        login(member, issuer, "recipe-a", remember=True)
        login(peer, issuer, "recipe-b")
        check_bearer(machine, member, peer, fixture["recipe-a"], fixture["recipe-b"], start)
        check_readings(member, peer, fixture["recipe-a"], fixture["recipe-b"], start)
        check_forms(member, peer, admin, fixture["recipe-a"], fixture["recipe-b"])
        check_session_api(member)
        check_bulk_deletions(member, peer, fixture["recipe-a"], fixture["recipe-b"])
        check_remembered(member, machine)
    print("Account isolation, Bearer scope, web forms, HTTPS and cookies passed.")


if __name__ == "__main__":
    main()

"""Behavior tests for the small WordPress PHP monitor helpers."""

import json
import shutil
import subprocess
import unicodedata
from pathlib import Path

import pytest


ROOT = Path(__file__).parents[1]
PLUGIN = ROOT / "wordpress-plugins" / "ccdshop-supervision" / "monitoring.php"
PHP = shutil.which("php")
DEGRADED = "Degrade"


def state_ascii(value):
    return unicodedata.normalize("NFKD", value).encode("ascii", "ignore").decode("ascii")


def php_value(expression):
    if not PHP:
        pytest.skip("PHP CLI is needed for the plugin helper tests")
    plugin_path = str(PLUGIN).replace("\\", "/")
    source = f'''\
function add_action(...$args) {{}}
function add_filter(...$args) {{}}
function wp_parse_url($url) {{ return parse_url($url); }}
define('ABSPATH', __DIR__ . '/');
require {json.dumps(plugin_path)};
echo json_encode({expression}, JSON_UNESCAPED_UNICODE);
'''
    try:
        result = subprocess.run([PHP, "-r", source], check=True, capture_output=True, text=True, encoding="utf-8")
    except OSError as error:
        pytest.skip(f"PHP CLI cannot run in this environment: {error}")
    return json.loads(result.stdout)


@pytest.mark.parametrize(
    ("code", "body", "latency", "expected"),
    [
        (200, "<h1>CCDAD-Shop</h1>", 120, "OK"),
        (200, "<title>Erreur</title>", 100, DEGRADED),
        (200, "", 100, DEGRADED),
        (302, "CCDAD-Shop", 50, DEGRADED),
        (503, "", 50, "Hors service"),
        (200, "CCDAD-Shop", 2501, DEGRADED),
    ],
)
def test_homepage_functional_and_http_states(code, body, latency, expected):
    result = php_value(
        "ccdshop_supervision_classify_home("
        f"{code}, {json.dumps(body)}, {latency}, 'CCDAD-Shop', 2000)"
    )
    assert state_ascii(result["state"]) == expected
    assert result["http_code"] == code
    assert set(result) == {"state", "summary", "http_code", "latency_ms"}
    if body.startswith("<"):
        assert body not in json.dumps(result, ensure_ascii=False)


def test_no_response_distinguishes_outage_from_probe_error():
    network = php_value("ccdshop_supervision_classify_home(null, '', 50, 'CCDAD-Shop', 2000, 'network')")
    probe = php_value("ccdshop_supervision_classify_home(null, '', 50, 'CCDAD-Shop', 2000, 'probe')")
    assert network["state"] == "Hors service"
    assert probe["state"] == "Inconnu"


def test_self_signed_exception_is_only_for_configured_vip_origin():
    vip = php_value("ccdshop_supervision_sslverify('https://192.168.122.100/info.php')")
    other = php_value("ccdshop_supervision_sslverify('https://192.168.122.11/info.php')")
    wrong_port = php_value("ccdshop_supervision_sslverify('https://192.168.122.100:444/info.php')")
    assert vip is False
    assert other is True
    assert wrong_port is True


def test_session_requires_incrementing_counter_across_two_hosts():
    good = php_value(
        "ccdshop_supervision_classify_session(["
        "['host'=>'web1','hits'=>10],['host'=>'web2','hits'=>11],['host'=>'web1','hits'=>12]])"
    )
    same_host = php_value(
        "ccdshop_supervision_classify_session(["
        "['host'=>'web1','hits'=>10],['host'=>'web1','hits'=>11]])"
    )
    broken = php_value(
        "ccdshop_supervision_classify_session(["
        "['host'=>'web1','hits'=>10],['host'=>'web2','hits'=>10]])"
    )
    assert good["state"] == "OK"
    assert good["hosts"] == ["web1", "web2"]
    assert state_ascii(same_host["state"]) == DEGRADED
    assert state_ascii(broken["state"]) == DEGRADED


def test_dashboard_uses_text_content_and_does_not_render_remote_body():
    source = PLUGIN.read_text(encoding="utf-8")
    assert "CCDAD-Shop, Supervision" in source
    assert source.count("Administration / supervision") == 1
    assert 'Base de données · CRUD réel' not in source
    assert "Environnement de test" in source
    assert "ha-demo/api-status.php" in source
    assert "intervalSeconds=15" in source
    assert "window.setInterval" in source
    assert ".innerHTML" not in source
    assert "esc_html(" in source
    assert "wp_remote_retrieve_body" in source  # used only for checks/parsing, not returned
    assert "ccdshop_demo_products" in source
    assert "$wpdb->insert" in source and "$wpdb->update" in source and "$wpdb->delete" in source
    assert "ccdshop_supervision_filesystem_v2" in source
    assert "probe-' . bin2hex(random_bytes(8)) . '.txt" in source
    assert "API servie par" in source


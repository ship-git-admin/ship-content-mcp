#!/bin/bash
# 手元の試験をまとめて動かす（WordPress は使わない。実機の試験は wp ship-content-mcp selftest）。
set -euo pipefail
cd "$(dirname "$0")/.."
PHP="${PHP_BIN:-php}"

echo "== PHP の構文"
BAD=$(find ship-content-mcp tests -name '*.php' -print0 | xargs -0 -n1 "$PHP" -l 2>&1 | grep -v '^No syntax errors' || true)
if [ -n "$BAD" ]; then echo "$BAD"; exit 1; fi
echo "OK"

echo "== PHP：署名の形・IP"
"$PHP" tests/php/run.php | tail -1

echo "== PHP：ACF の構造を読む（架空の ACF）"
"$PHP" tests/php/schema_reader_test.php tests/fixtures/acf_schema.synthetic.json | tail -1

echo "== PHP：ACF の値の検証・差分（架空の入力欄）"
"$PHP" tests/php/validator_test.php | tail -1

echo "== PHP：写真（形式・分割・base64・位置情報の削除）"
"$PHP" tests/php/media_test.php | tail -1

echo "== 写真の区画・仕上げの曲線・元の記事の読み取り"
"$PHP" tests/php/photo_test.php | tail -1

echo "== 元の記事との照合（リンク・数値・商品名・写真の出どころ）"
"$PHP" tests/php/source_audit_test.php

echo "== 元の記事を読む部品（サイト固有のクラス名に頼らない）"
"$PHP" tests/php/source_reader_test.php

echo "== 制作方針の「そろえる表記」の読み取り"
"$PHP" tests/php/notation_test.php | tail -1

echo "== 下書きの通読（review-draft の確かめごと・制作方針の節）"
"$PHP" tests/php/review_test.php | tail -1

echo "== 学んだルール（直しの記録・候補・選び方・字数の上限）"
"$PHP" tests/php/lessons_test.php | tail -1

echo "== 制作方針を行ごとに直す（update-policy）"
"$PHP" tests/php/policy_edit_test.php | tail -1

echo "== 記事ごとの計測（時間・往復・混ざり・外で変えた欄）"
"$PHP" tests/php/metrics_test.php | tail -1

echo "== 参考の記事（読み分け・選び方・同じ言い回しと参考の記事にしかない言葉）"
"$PHP" tests/php/reference_test.php | tail -1

echo "== 制作方針の出力（contracts/policy_output.schema.json）"
"$PHP" tests/php/policy_output_test.php | python3 -I -c '
import json, sys
d = json.load(sys.stdin)
try:
    import jsonschema
    schema = json.load(open("contracts/policy_output.schema.json"))
    for k in ("empty", "saved"):
        jsonschema.validate(d[k], schema)
except ImportError:
    print("（jsonschema がないため、形の検査は飛ばしました）")
assert d["empty"]["version"] == 1 and d["saved"]["version"] == 2 and d["revision"] == 2
assert d["saved"]["type_policy"] == "施工後の写真は基本PC2カラム。\n写真1枚なら1カラムでもよい。"
assert d["history_len"] == 3
print("OK")
'

echo "== 中継プログラム"
# 出力の形を指定する（Node 22 は画面でないとき TAP で出すため）。合否は終了コードで決める。
if ! out=$(node --test --test-reporter=spec tests/node/bridge.test.mjs 2>&1); then
  echo "$out"
  exit 1
fi
echo "$out" | grep -E '^ℹ (pass|fail)' || true

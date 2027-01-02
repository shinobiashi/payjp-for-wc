---
name: flow-scenarios
description: 注文と決済フローの場面（Webhook・ポーリング・戻り URL・管理画面の保存・完了・キャンセル・返金など）を、PAY.JP をスタブにして wp-env の実物の WooCommerce で流し、HPOS の有効・無効と、修正の前後で結果を比べる。実際の送信も課金もしない。作った注文は最後に消す。「修正前後の動きを比べて」「HPOS の有効・無効で確かめて」「この issue を実機で再現して」「wp-env で場面を流して」「決済の経路を変えたので確かめて」などと言われたら使う。決済の状態を変えるコード（確定・売上確定・取り消し・返金・Webhook）を直したときは、PHPUnit の後にこれで確かめる。
---

# 決済フローの場面の確認（flow-scenarios）

PHPUnit はスタブの注文で動くので、WooCommerce がメタや状態を書く順番、メール、HPOS との違いは見えない。
このスキルは、本物の WooCommerce の注文で場面を流し、手順ごとに「注文の状態・PAY.JP への送信・注文メモ・メール・ログ」を出して比べる。

**確かめられること**
- Webhook・ポーリング・戻り URL・状態の変更・返金・編集画面の保存の後に、注文がどうなり、PAY.JP に何を送るか
- HPOS の有効・無効で結果が同じか
- 修正前の版（コミット・タグ）と、今の作業ツリーの結果の差
- 注文メモとメールの文面（日本語の翻訳を含む）

**確かめられないこと**
- PAY.JP への実際の送信。スタブの答えは `class-flow-scenarios.php` の `answer_as_payjp()` に書いたもので、本物がそう答える保証はない
- ブラウザの画面と payments.js（`compat-check` スキル、`docs/testing.md`）
- 2 つの処理が同時に走る場面（`docs/testing.md` の「wp-env の注意点」）
- PHP のプロセスをまたぐこと。1 つのファイルの場面はすべて同じプロセスで動く。手順ごとに注文と設定は読み直すが、`did_action()` の回数や
  静的変数は前の場面から残る（`Payjp_Subscriptions` は、定期購入の編集画面の保存を `did_action()` で見分ける）。疑わしいときは、場面を別のファイルに分けて流す

報告には、PAY.JP への送信がスタブであることを必ず書く。

## 使い方

1. 開発環境を起動する（`npm run env:start`）
2. 場面のファイルを **scratchpad に** 書く（リポジトリに置かない）。`scripts/examples/authorized-payment-method.php`（#95）が見本
3. 流す:

```bash
R=.claude/skills/flow-scenarios/scripts/run.sh

bash "$R" <scratchpad>/74.php --out <scratchpad>/74                # 今の作業ツリー（未コミットの変更も含む）
bash "$R" <scratchpad>/74.php --out <scratchpad>/74 --base main    # main との差も出す
```

4. 出力を読む。**直す前に一度流して、問題が再現することを先に確かめる**。再現しない場面は、直した後に通っても何も示さない

1 回の起動に数秒、`--base` を付けると 4 回分かかる。1 つずつ順に流す。同時に流すとデータベースのデッドロックで注文が作りかけになるので、
別の `run.sh` と重なったときも、後のほうが待つ。

## 結果の読み方

- `valid` / `NOT VALID`: その回の結果を使ってよいか。`NOT VALID` なら差は出さず、終了コードは 1。次のときになる
  - 場面の途中で例外・`exit`・fatal error が出た
  - スタブに答えの無いリクエストが飛んだ
  - データベースのエラーが出た、作ったデータが残った
  - 読み込んだ版や注文の保存方式が、頼んだものと違った
- **終了コード 0 は「流せた」という意味で、「動きが正しい」という意味ではない**。差と、`<out>` の `after-hpos.txt` などの中身を読んで判断する
- `HPOS and posts storage` は、ふつう `the same`。違えばどちらかの保存方式だけの不具合を疑う
- `before and after` の差が、直したかった場面だけに出ているか。ほかの場面に出ていれば、意図しない変更
- 注文・フロー・返金の ID は `{order 1}` のように置き換えてあるので、そのまま比べられる
- `log: PHP message …` は、その手順で出た PHP の警告・通知。その回は `valid` のままなので（警告を直す変更の前後も比べられるように）、
  `valid` の行の下に出る `PHP messages in the scenarios` の一覧も読む

## 場面の書き方

ファイルの中では `$fs`（`Flow_Scenarios`）が使える。

```php
<?php
$fs->scenario(
	'フローの金額が注文より少ない',
	static function ( Flow_Scenarios $fs ) {
		$id   = $fs->order( 'card', array( 'total' => 5000, 'flow' => array( 'amount' => 1000 ) ) );
		$flow = $fs->flow( $id );
		$fs->set_flow( $flow, array( 'status' => 'succeeded' ) );                                      // お客様が支払った
		$fs->step( 'webhook', $id, static fn() => $fs->webhook( 'payment_flow.succeeded', $flow ) );
		$fs->step( 'completed', $id, static fn() => wc_get_order( $id )->update_status( 'completed' ) );
	}
);
```

| メソッド | すること |
|---|---|
| `order( $method, $args )` | 支払い画面を開いた直後の注文を作る。`$args`: `total`・`capture_method`・`flow`（フローの値。`false` ならフローなし）・`needs_processing`（`false` でダウンロード商品だけの注文）・`customer_id`・`meta` |
| `add_flow( $data )` / `set_flow( $id, $data )` / `flow( $order_id )` | PAY.JP 側のフローを足す / 変える / 注文のフロー ID を読む |
| `change( $order_id, $props )` | 準備として注文を変える。結果は出力しない |
| `step( $label, $order_id, $run )` | 1 つのことを 1 つのリクエストとして行い、結果を出力する |
| `webhook( $type, $flow_id, $data )` | Webhook を届ける。`$data` で本文だけを変えると、古い配信を再現できる |
| `poll( $order_id )` / `return_url( $order_id )` | ポーリングを 1 回行う / お客様が戻り URL を開く |
| `open_edit_screen( $order_id )` / `save_edit_screen( $opened, $fields )` | 注文の編集画面を開いたときの値を控える / 後でその値のまま保存する |
| `answer_with( $callback )` | スタブの答えを差し替える（`WP_Error` で無応答、`array( 402, $body )` で拒否、`null` でスタブに任せる） |

- 確かめたい動きは `step()` の中に書く。外で起きた PAY.JP への送信と警告は `(change)` や `(outside a step)` として出るが、注文の状態・メモ・メールは出ない
- 注文のオブジェクトを `step()` の外から持ち込まず、中で `wc_get_order()` を呼ぶ。前の手順の古い値が混ざる
- `step()` はセッションの無いリクエスト（Webhook・cron と同じ）として始まる。セッションを使うのは `return_url()` だけ（#92）
- 定期購入の更新は WCS の入口から動かす（`docs/testing.md`）。`wcs_create_subscription()` で作ったものも最後に消える。
  保存カードの課金など、スタブに無いリクエストは `answer_with()` で答える
- `customer_id` に既存のユーザーを渡すと、WooCommerce がそのユーザーのメタ（`paying_customer` など）を変え、元に戻らない。既定の 0（ゲスト）で
  足りなければ、場面の中でユーザーを作って消す
- 場面の中でオプションを保存しない。保存した値は元に戻らない。`pre_option_…` のフィルターで変え、終わったら外す

## サイトに残るもの・残らないもの

- PAY.JP の設定（キー・Webhook トークン）はこのプロセスの中だけ固定値に置き換える。サイトの実際のキーは読まず、場面の中で設定を保存しても DB には書かれない
- HPOS の設定も保存しない。プロセスの中だけで切り替える
- PAY.JP 以外への通信も止める。メールは送らず、WP Mail Logging も読み込まないので記録にも残らない。WooCommerce のログにも書かない
- 作った注文・定期購入・返金・商品は、途中で失敗しても最後に消し、残っていないかを数える
- 注文の ID は進む。fatal error を起こすと `debug.log` に残る
- 強制終了（`kill -9`・Docker の停止）したときだけデータが残る。次で、このスキルの目印（注文と商品はメタ `_flow_scenarios_run`、
  予約はそのログの `created by flow-scenarios`）が付いたものだけを消す:

```bash
bash .claude/skills/flow-scenarios/scripts/run.sh cleanup
```

## 制限

- 翻訳は、流す版の `languages/` のものを使う。サイトに WP.org の言語パックがあっても使わない
- `--base` で差し替わるのは `includes/` と `languages/`。`payjp-for-wc.php` は両方とも作業ツリーのものを使う（違いがあれば `note:` が出る）
- `--base` の版に無いメソッドやクラスを、場面から直接呼ばない。入口（Webhook・状態の変更など）から動かす

## このスキルを直したとき

見本を、#95 の修正の前と比べて流す:

```bash
bash .claude/skills/flow-scenarios/scripts/run.sh .claude/skills/flow-scenarios/scripts/examples/authorized-payment-method.php \
  --out <scratchpad>/self --base f479347
```

4 回とも `valid`、保存方式の違いは `the same`、修正の前後は、途中で銀行振込に変えた場面にだけ差が出る（`not changed` の場面は同じ）。
`scripts/` の PHP にも PHPCS と PHPStan がかかる（CLAUDE.md の必須チェック）。

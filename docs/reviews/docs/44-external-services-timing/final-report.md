# dev-cycle 最終報告: docs/44-external-services-timing

## 開発内容
- **タスク:** issue #44。readme の External Services に、PAY.JP API のすべての呼び出しと、payments.js を読み込むすべてのページを書く
- **PR:** #48 https://github.com/shinobiashi/payjp-for-wc/pull/48
- **承認された計画:**
  - `readme.txt` の When called（API）と When loaded（payments.js）を、実装で確かめた全経路に合わせて書き直す
  - payments.js の説明文の「on the checkout page」も消す（計画承認時に判断。推奨どおり）
  - 注文完了ページも含める（同上）
  - `docs/wporg/payjp-for-wc-stable-readme-ja.po` を同じ PR で更新する
  - Changelog は足さない（1.0.2 の bump で書く）
- **コミット:**

  | sha | メッセージ |
  |---|---|
  | 0042a6f | docs: list every PAY.JP API call and payments.js page in External Services |
  | 5895ff7 | docs: say the Add payment method page calls PAY.JP when opened（R1-1・R1-2） |
  | 8ffea73 | docs: keep the card-added return in the My Account call timing（R2-1） |
  | cd1a8cf | docs: record review-loop for #44 |
  | c9def95 | docs: stop calling every subscription renewal a background call（G1-1・G1-2） |
  | 81505a9 | docs: record dev-cycle gate round 1 |
  | 911c150 | docs: record dev-cycle gate round 2（G2-1） |
- **設計ドキュメントからの逸脱:** なし

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 2・範囲外 2（Medium 1・Low 1）・Low 2 | 2（5895ff7） | 4 |
| R2 | R1 の 2 件とも解消。新規 Medium 1 | 1（8ffea73） | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 2 | 2 | 0 | 未収束 |
| G2 | Copilot | 1 | 1 | 0 | 未収束 |
| G3 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Medium | 訳が、更新の決済までバックグラウンドの処理と読める（R1-L1 と同じ） | c9def95 | https://github.com/shinobiashi/payjp-for-wc/pull/48#discussion_r4904049777 |
| G1-2 | Copilot | Medium | 英文の「in the background」が更新の決済にも掛かる。WCS の「今すぐ更新」と管理者の再試行は同期的に走る | c9def95 | https://github.com/shinobiashi/payjp-for-wc/pull/48#discussion_r4904049808 |
| G2-1 | Copilot | Low | 状態ファイルの「現在のステップ」がログと食い違って見える（値は正しかった。表記を明確化） | 911c150 | https://github.com/shinobiashi/payjp-for-wc/pull/48#discussion_r4904093487 |

### 修正しなかった指摘（PR 上で未解決のまま残してある）
なし。backlog に送ったもの（PR のスレッドではない）:
- **R1-X1（Medium、範囲外）:** 「Data sent」には、メールアドレスを送る場面が「カードを保存するとき」とだけ書かれている。実際は次の場面でも送る。issue #44 の対象外なので変えていない。**1.0.2 のリリース前に判断が必要**
  - 「決済方法を追加」ページを開いたとき
  - 1.0.2 より前の定期購入で、更新の決済時に Customer を作るとき
- **R1-X2（Low、範囲外）:** FAQ に、マイアカウントからのカードの追加が書かれていない
- **R1-L2（Low）:** 訳の「注文の完了時」が「注文を確定したとき」とも読める
- R1-L1 は G1 で修正済み

## 品質ゲート
- **CI:** https://github.com/shinobiashi/payjp-for-wc/actions/runs/49113135148 green（911c150）
- **品質チェック:** PHP の変更なし。PO は msgid 97 件がすべて readme と一致し、`msgfmt --check` OK
- **見た目:** 対象外（readme と PO のみ）
- **payments.js の読み込み（wp-env で実測）:**
  - あり: チェックアウト、注文完了、「決済方法を追加」
  - なし: カート
  - order-pay はコードで確認

## 次にできること（人間の判断）
- 保留分の修正: PR 上に保留のスレッドは無い
- R1-X1（Data sent のメールアドレス）を 1.0.2 で直すかの判断。直すなら別 PR（readme と PO）。issue を起こすかも判断が必要
- クライアントへの共有: #44 の文面は 2026-12-13 の判断で「承認された」扱い。ただし 11-16 に Slack で送った文面はリポジトリにも memory にも無く、この作業では比べていない。比べられたのは issue #44 の例文とページの一覧で、そこから次の 5 点が違う。送った文面と違うかどうかは、Slack で確かめてほしい
  - 注文の完了時（仮売上のキャプチャ）の呼び出しを残した（例文から抜けていた）
  - マイアカウントのカードの登録は、「決済方法を追加」ページを開いた時点から呼ぶと書いた
  - 定期購入の更新の決済は「通常はバックグラウンド」とし、「バックグラウンド」は処理中の決済の確認だけに付けた
  - payments.js を読み込むページに、注文完了ページを足した
  - payments.js の説明文から「on the checkout page」を消した（タイミングの 2 項目の外の、3 つ目の文）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`

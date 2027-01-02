# レビューベースライン(許容済み指摘リスト)
レビュー時、ここに記載された項目は指摘しないこと。

## 形式
- [カテゴリ] 対象範囲 — 許容理由

## 許容項目
<!--
- [WPCS] (例)Yoda condition 非適用 — チーム規約で不採用
- [DB] (例)$wpdb 直接クエリは Repository クラス内に限り許容 — 抽象化済みのため
-->
- [PO] `docs/wporg/*.po` のヘッダーに `Last-Translator` / `Language-Team` が無い — GlotPress のエクスポートをそのまま保存しているため（`msgfmt -c` の警告は取り込みに影響しない）
- [WC] `class-payjp-flow-amount.php` の `prepare_cancellation()` が、`get_base_data()` を保存前の値として使う — 読み込み済みの注文では `set_total()` などは `changes` にだけ入り、`get_base_data()` が返す `data` は保存済みの値のまま（WC 9.0.0・11.4.1 のソースと、実際の保存フックで HPOS の有効・無効の両方を確認。#118 G3-1）

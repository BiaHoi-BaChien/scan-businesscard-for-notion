# scan-businesscard-for-notion

名刺画像をOpenAI APIを利用して解析し、Notionに登録する

## 必要環境

- PHP (8.2 以上を推奨)
- Composer
- Node.js / npm (もしくは pnpm/yarn)
- SQLite3（デフォルト構成）
  - PHP の SQLite ドライバ（`pdo_sqlite` / `sqlite3` 拡張）を有効にしてください。Windows の場合は `php.ini` で `extension=pdo_sqlite` をコメント解除し、Linux の場合は `sudo apt install php8.2-sqlite3` などで追加できます。

## セットアップ手順

1. リポジトリをクローンします。
2. `.env.example` を `.env` にコピーし、後述の環境変数（`OPENAI_API_KEY`、`NOTION_API_KEY`、`NOTION_DATA_SOURCE_ID`、`NOTION_VERSION`、`NOTION_PROPERTY_MAPPING` など）を設定します。
3. 依存関係をインストールします。
   - バックエンド: `composer install`
   - フロントエンド: `npm install`
4. SQLite を利用する場合は、`.env` の `DB_DATABASE` で指定したパスに空のファイルを作成します（例: `touch database/database.sqlite`）。
5. マイグレーションと管理者作成コマンドを実行します。
   - `php artisan migrate`
   - `php artisan user:create-admin`
6. 開発サーバーを起動します。
   - バックエンド API: `php artisan serve`
   - フロントエンド（Vite 等）: `npm run dev`

## 環境変数

`.env` には以下を設定してください。

| 変数名 | 説明 |
| --- | --- |
| `DB_DATABASE` | SQLite ファイルのパス。例: `database/database.sqlite` |
| `OPENAI_API_KEY` | OpenAI API キー。 |
| `OPENAI_MODEL` | 名刺画像の解析に使うモデル名。未設定時は `gpt-6-sol`。Chat Completions API で画像入力と JSON モードに対応するモデルを指定してください。 |
| `NOTION_API_KEY` | Notion のインテグレーションシークレット。 |
| `NOTION_DATA_SOURCE_ID` | 登録先データソース ID。 |
| `NOTION_PROPERTY_MAPPING` | Notion のプロパティ対応表 JSON。例: `{ "name": {"name": "名前", "type": "title"} }` |
| `NOTION_VERSION` | Notion API バージョン（例: `2026-03-11`）。 |

モデルを切り替えるには、`.env` の `OPENAI_MODEL` を変更します。設定をキャッシュしている環境では、変更後に `php artisan config:cache` でキャッシュを再生成してください。

デフォルトには、画像入力と構造化出力に対応する [GPT-6 Sol](https://developers.openai.com/api/docs/models/gpt-6-sol) を採用しています。実際の名刺画像での精度比較は未実施です。

## 認証とユーザー

- ログインはパスワード認証で行います。
- 初期ユーザーは `php artisan user:create-admin` を実行し、対話的にユーザー名とパスワードを入力して作成します。
- 同じユーザー名でコマンドを再実行するとパスワードを更新し、そのユーザーの既存セッションと自動ログインCookieを次のリクエストで無効にします。登録済みパスキー自体は削除せず、新しいログインに使用できます。
- アプリ内からユーザーを追加・削除することはできません。初期ユーザーのみで運用します。
- パスワードは復号できないhashのみをデータベースへ保存します。
- [spatie/laravel-passkeys](https://github.com/spatie/laravel-passkeys) を使ったパスキー認証に対応しています。`composer install` で依存関係を取得後、`php artisan migrate` を実行すると `passkeys` テーブルが作成されます。ログイン画面の「パスキーを使用する」ボタンやダッシュボードの「パスキー登録」カードからセットアップできます。
- パスキーの登録・認証要求は、発行したセッション内で10分間・1回だけ利用できます。同じ操作を別タブで開始すると先の要求は無効になるため、期限切れや失敗時は最初からやり直してください。
- セッションのパスワード整合検証を導入する前から残っているログインセッションでは、一度再ログインが必要です。
- ログイン画面とダッシュボードはフレーム内に表示できません。通常のブラウザ画面で直接開いてください。
- 解析中に別タブからログアウトした場合、先に実行中の処理がセッションを保存してからログアウトし、一時写真を削除します。待ち時間が60秒を超えて HTTP 409 が返った場合は、処理の完了後にもう一度ログアウトしてください。セッションの排他制御には、同じセッションを処理する全プロセスから利用できるロック対応キャッシュが必要です。単一サーバーでは既定のファイルキャッシュを利用できます。

### パスワードのハッシュ検証

`user:check-password` コマンドで、入力パスワードがDBに保存されたハッシュと一致するかを直接確認できます。

```
php artisan user:check-password {username} {password}
```

一致すれば exit code 0、異なれば 1 を返します。ユーザー名が存在しない場合はエラーを表示します。シェルで `!` などの特殊文字を含むパスワードを扱う場合は、`'{password}'` のようにシングルクォートで囲むか、パスワード引数を省略すると対話的に非表示入力できます。

## ファイルアップロードと処理フロー

- 表面・裏面の片方または両方を選択できます。JPG・PNG形式で1枚につき4MBまでです。PHP の `upload_max_filesize` は4M以上、`post_max_size` は2枚分と送信時の付加情報を含めて10M以上を推奨します。
- カメラで撮影するか、画像を選択するとプレビューが表示されます。PCでは各面に画像をドロップすることもできます。向きが違う場合は、表面・裏面それぞれの「左に90°回転」「右に90°回転」で調整してください。「選択を解除」で片面だけ取り消せます。
- 「解析する」を押すと、プレビューの向きで画像を送信します。解析結果を確認してから「写真付きでNotionに登録する」を押すと、解析に使った画像がそのまま添付されます。解析後に写真を選び直した場合は、再度解析してください。
- 拡張子が `.jpg`、`.jpeg`、`.png` の写真を選べます。JPEGとPNGは画像データから判別し、送信時の拡張子とMIMEタイプを実際の形式に合わせます。端末にある元の写真は変更しません。
- 手動で回転した画像やExif付きの画像は、ブラウザで向きを反映してから送信します。変換時は長辺を最大4,096ピクセルとし、4MBを超える場合はさらに縮小します。
- 画像の変換中に「キャンセル」を押すと、進行中の変換結果を破棄し、追加の変換や送信を止めます。選択した画像と向きはそのまま残ります。「入力内容をクリア」でフォームと一時保存した写真をリセットできます。

## Notion への登録

- `NOTION_PROPERTY_MAPPING` の JSON により、解析結果のフィールド名と Notion プロパティを対応付けます。
- 解析結果の「名刺交換日」には、端末の今日の日付が入ります。別の日を選ぶか、日付が不明な場合は空欄にして登録できます。
- 名刺交換日は、Notionの「名刺交換した日」に[日付型](https://developers.notion.com/reference/page-property-values#date)で時刻を含めずに保存します。既存の設定に `exchange_date` がなくてもこの項目を使います。登録先の項目名が「交換日」の場合は、`NOTION_PROPERTY_MAPPING` に `"exchange_date":{"name":"交換日","type":"date"}` を追加してください。
- 登録先に「写真」という名前の「ファイル＆メディア」プロパティが必要です。既存の設定に `photo` がなくても「写真」を使います。別の名前を使う場合は `NOTION_PROPERTY_MAPPING` に `"photo":{"name":"名刺画像","type":"files"}` を追加してください。
- Notion のインテグレーションには、対象データベースの読み取り・挿入・更新権限を付与してください。
- 確認後に登録ボタンを押すと、[Notion のファイルアップロード API](https://developers.notion.com/guides/data-apis/uploading-small-files) で表面、裏面の順に選択した写真を送信し、連絡先と一緒にページを作成します。写真の送信に失敗した場合はページを作成しません。保存期限内なら再解析せずに登録をやり直せます。
- ページ作成後に写真の添付を確認できなかった場合は、「写真だけを再送する」を押してください。作成済みのページを読み直し、不足している面だけを送信します。連絡先は変更せず、ページも追加しません。[Notion のファイル欄は一覧ごと更新される](https://developers.notion.com/reference/page-property-values#files)ため、別のファイルが追加されていて安全に更新できない場合は処理を止めます。
- 添付の確認にはアップロードID、または [Notionが返す一時URL](https://developers.notion.com/guides/data-apis/retrieving-files) から取得した画像と原本のバイト比較を使います。取得先は許可したNotion用のS3保存先に限定し、APIキーは送りません。同名でも画像が異なる場合や取得できない場合は、上書きと登録完了時の自動削除を止めます。一時保存の期限内にNotionの写真欄を確認してください。
- 解析に成功した写真は `storage/app/private/card-photos` に暗号化して一時保存します。全ての写真の添付を確認したとき、再解析の開始時、クリア時、ログアウト時（パスワード変更による強制ログアウトを含む）に削除します。別のタブで解析した名刺を古い画面からクリアすることはできません。
- 一時写真の保存期限は解析から `SESSION_LIFETIME` 分です。期限切れの写真は登録・再送の試行時または次の解析成功時に削除します。期限が切れた場合は、作成済みのページに手動で写真を追加してください。削除の失敗はログに記録し、ログアウトは続行します。

## テスト・ビルド

- バックエンドの自動テスト: `php artisan test`
- マイグレーション検証: `php artisan migrate --pretend`
- フロントエンドのビルド: `npm run build`
- ビルド後に `npm run test:photos` で、プレビューと送信画像の向き、画像形式の判定、変換中のキャンセルを検証できます。ローカルのGoogle Chromeを使用します。Microsoft Edgeを使用する場合は環境変数 `CHROME_CHANNEL` に `msedge` を指定してください。外部APIへの送信は行いません。
- 必要に応じて型チェックやリンター（`npm run lint` など）を実行してください。

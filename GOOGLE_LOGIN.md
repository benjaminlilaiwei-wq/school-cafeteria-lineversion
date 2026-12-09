# GoogleログインとLINE連携の設定

このシステムは、サーバー側の Google ログインを使います。ブラウザ用の JavaScript ライブラリは使いません。秘密の値は、このファイルや GitHub に書きません。Render の Environment にだけ入れます。

リポジトリの中には、公開サイトのホスト名が入っていません。そのため、ここでは仮の URL を確定値として書きません。Render の画面に出ている URL を、そのまま使ってください。

基本のスコープは `openid`、`email`、`profile` の3つです。

## A. Google Cloud のプロジェクト

1. [Google Cloud Console](https://console.cloud.google.com/) を開きます。
2. Google アカウントでログインします。学校の Workspace を使う場合は、そのアカウントで開きます。
3. 画面上部のプロジェクト名をクリックします。
4. 「新しいプロジェクト」を選びます。
5. プロジェクト名の例は `olimeal` です。組織は、学校の Workspace に入っているならその組織、個人の Gmail なら「組織なし」で構いません。
6. 「作成」を押し、作成したプロジェクトが選ばれていることを確認します。

## B. Google Auth Platform

メニューの名前は、画面によって「Google Auth Platform」または「API とサービス」の「OAuth 同意画面」です。どちらも同じ設定です。

### Branding（ブランディング）

1. 左のメニューから Branding、または OAuth 同意画面を開きます。
2. アプリ名の例は `OliMeal` です。ログイン画面にこの名前が出ます。
3. ユーザーサポートメールに、自分のメールアドレスを選びます。
4. ロゴは空のままで構いません。ロゴを入れると、Google の審査が必要になることがあります。

### Audience（利用者）

次のどちらかを選びます。

- **Internal（内部）**: 生徒と教職員が、同じ学校の Google Workspace だけでログインする場合。個人の Gmail ではログインできません。学校の Workspace 管理者だけが、この選択肢を使えます。
- **External（外部）**: 個人の Gmail も使う場合。学校の Workspace と Gmail の両方を受け付けます。

External を選んだときは、公開ステータスを最初は「テスト」にします。テストユーザーに、最初に動作確認する Google アカウントを追加します。テスト中は、追加したアカウントだけがログインできます。確認が終わってから「本番環境」にします。今回の3つのスコープは、通常は追加の審査なしで公開できます。

### 開発者の連絡先

Developer contact、またはデベロッパーの連絡先に、自分のメールアドレスを入れます。Google からの連絡用で、ログイン画面には出ません。

### スコープ

Data Access、またはスコープの画面で、次の3つだけを追加します。

- `openid`
- `email`
- `profile`

同意画面では `https://www.googleapis.com/auth/userinfo.email` と `https://www.googleapis.com/auth/userinfo.profile` と表示されることがあります。上の3つと同じ意味です。カレンダーやドライブのスコープは追加しません。

保存して次へ進みます。

## C. OAuth クライアント

1. 左のメニューから「クライアント」、または「API とサービス」→「認証情報」を開きます。
2. 「認証情報を作成」→「OAuth クライアント ID」を選びます。
3. アプリケーションの種類は **ウェブ アプリケーション** です。
4. 名前の例は `OliMeal Web` です。
5. **承認済みの JavaScript 生成元** は空のままで構いません。このログインは、ブラウザ用の Google ライブラリを使わず、サーバーが Google へ移動する方式です。
6. **承認済みのリダイレクト URI** には、下の手順でコピーした URL を1つだけ貼ります。

受け口のプログラムは `api/auth/google-callback.php` です。完全な URL は、Render に出ているホスト名で決まります。デプロイしたあと、ブラウザで次のアドレスを開きます。

`https://（Render のサービス画面に出ている URL）/api/auth/redirect-uri.php`

画面の `redirectUri` に出た文字列を、最後の1文字までコピーして、Google の「承認済みのリダイレクト URI」に貼ります。形は次のとおりです。ホスト名は、Render に表示されているものに置き換えてください。

`https://（RenderのURL）/api/auth/google-callback.php`

`APP_BASE_URL` または `GOOGLE_REDIRECT_URI` を Render に入れたあと、もう一度 `redirect-uri.php` を開きます。そこに出た URL と、Google に登録した URL が同じであることを確認します。`fixed` が `true` なら、サーバーは環境変数の URL を使っています。`fixed` が `false` のときは、まだ環境変数が入っておらず、そのとき開いたホストから仮に組み立てた URL です。本番では、環境変数を入れて `fixed` が `true` になった URL を Google に登録します。

作成すると、クライアント ID とクライアント シークレットが表示されます。シークレットはこのときしか全部は見えないことがあります。メモして、次の Render の設定に貼ります。GitHub や HTML には貼りません。

## D. Render の環境変数

Render のサービスを開き、Environment に追加します。値は Google Cloud Console と Render の画面からコピーします。Git のコミットには入れません。

| 変数名 | 何のためか | どこから取るか | どこに入れるか |
| --- | --- | --- | --- |
| `GOOGLE_CLIENT_ID` | どの OAuth クライアントでログインするか | クライアント作成後のクライアント ID | Render の Environment |
| `GOOGLE_CLIENT_SECRET` | サーバーが Google とやり取りする秘密 | 同じクライアントのシークレット | Render の Environment。GitHub には入れない |
| `APP_BASE_URL` | ログイン後に戻るサイトの URL | Render のサービス URL。末尾の `/` は付けない | Render の Environment |
| `GOOGLE_REDIRECT_URI` | Google が戻ってくる URL | `redirect-uri.php` の `redirectUri`。`APP_BASE_URL` を入れた場合は空でも、その URL に `/api/auth/google-callback.php` を付けたものになる | Render の Environment |
| `ADMIN_GOOGLE_SUBS` | 管理者にする Google のシステム ID | マイページの「システムID」。複数人はカンマ区切り | Render の Environment |
| `GOOGLE_HOSTED_DOMAIN` | 学校の Workspace だけに限るとき | 学校のドメイン。例は学校のメールの `@` より後ろ。個人の Gmail も使うなら空 | Render の Environment |
| `LINK_CODE_PEPPER` | LINE 連携コードをハッシュする追加の秘密 | 自分で長いランダムな文字列を作る。空ならクライアントシークレットから作る | Render の Environment |
| `SUPABASE_URL` | 予約と来客記録の保存先 | 既存の Supabase の Project URL | Render の Environment |
| `SUPABASE_KEY` | Supabase をサーバーから読む秘密 | `sb_secret_` で始まる secret key、または service_role のキー。publishable や anon では中身が空になる | Render の Environment |

保存したあと、Render が再起動するまで待ちます。環境変数は、再起動後の新しいプロセスから読まれます。

## E. 管理者の登録

`ADMIN_GOOGLE_SUBS` が空のあいだも、一般の Google ログインはできます。管理者だけの機能は使えません。予約一覧の全件、LINE の設定、混雑の実績入力、予測モデルの再計算は、ここに登録したアカウントだけが操作できます。

1. 自分の Google アカウントでサイトにログインします。
2. マイページを開きます。
3. 「システムID」をコピーします。これが Google の `sub` です。表示名やメールアドレスではありません。
4. その値を Render の `ADMIN_GOOGLE_SUBS` に入れます。
5. Render を再起動し、もう一度同じ Google アカウントでログインします。

登録する前は、管理画面の予約一覧や実績の保存は「管理者のGoogleアカウントでログインしてください」と出ます。

## F. 公開後の確認

上から順に確認します。

1. サイトの「Googleでログイン」を押します。
2. Google のアカウント選択が出て、サイトに戻ります。
3. 名前が表示されます。
4. 「ログアウト」を押すと、名前が消えます。
5. もう一度ログインし、別のページへ移動します。名前が残ります。
6. ページを再読み込みしても残ります。
7. マイページで「LINEと連携する」を押し、出たコードを LINE 公式アカウントのトークへ送ります。
8. LINE に完了のメッセージが来て、マイページを開き直すと「連携済み」になります。
9. Web で予約した内容と、LINE で予約した内容が、同じマイページに出ます。同じ名前の別の人の予約は混ざりません。
10. マイページのシステムIDを `ADMIN_GOOGLE_SUBS` に入れたあと、管理画面の予約一覧が開くことを確認します。入れてないアカウントでは開きません。

うまくいかないときは、次を確認します。

- Google に登録したリダイレクト URI と、`redirect-uri.php` の `redirectUri` が完全に同じか
- External でテスト中のとき、そのアカウントがテストユーザーに入っているか
- `GOOGLE_CLIENT_ID` と `GOOGLE_CLIENT_SECRET` が、同じクライアントのものか
- サイトが `https` で開いているか

LINE の連携コードは10分で期限切れになり、1回しか使えません。別の Google アカウントへ付け替えるには、先に「連携を解除する」を押します。解除しても、過去の予約とアンケートの回答は消えません。

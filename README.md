# LinkMeta

LinkMeta is a lightweight, self-hosted PHP API that turns a public webpage URL into the title, description, and image for a link preview. Use it in bookmarks, feeds, chat apps, or publishing tools.

![LinkMeta’s local demo showing a form and a sample link preview card](docs/preview.png)

## Quickstart

Use PHP 8.4 or newer with the cURL and DOM extensions enabled. No Composer packages are required.

```sh
git clone https://github.com/ranukah/LinkMeta.git
cd LinkMeta
LINKMETA_API_KEYS=local-dev-key php -S 127.0.0.1:8000
```

In another terminal, request a preview. The built-in PHP server and example key are for local development.

```sh
curl --get 'http://127.0.0.1:8000/index.php' \
  -H 'Authorization: Bearer local-dev-key' \
  --data-urlencode 'url=https://example.com/'
```

```json
{
  "title": "Example Domain",
  "url": "https://example.com/",
  "description": "",
  "image": ""
}
```

Open [the local preview demo](http://127.0.0.1:8000/examples/preview.html) to render the same response as a card. Enter a public URL and your API key.

## API

`GET /index.php` takes one URL-encoded `url` parameter. Send the key in `Authorization: Bearer <key>`. If you used an earlier checkout, move the old `api_key` query parameter to this header.

The JSON response contains four strings. `url` contains the requested URL. For each preview field, LinkMeta checks Open Graph, then Twitter Card tags, then HTML metadata. The HTML fallbacks are `<title>`, `<meta name="description">`, and `<link rel="image_src">`. The first usable value wins, and missing values are empty strings. Relative image URLs resolve against the final page URL and its `<base href>` when present.

Only metadata in the downloaded HTML is read. Pages that inject tags with JavaScript need to serve those tags in the initial HTML to produce a preview.

Errors contain a human-readable `error` and a machine-readable `code`.

| HTTP status | Meaning | Example code |
| --- | --- | --- |
| 400 | Missing, invalid, or disallowed URL | `invalid_url` |
| 401 | Missing or incorrect bearer key | `unauthorized` |
| 405 | Unsupported HTTP method | `method_not_allowed` |
| 502 | Unavailable page, invalid redirect, or unusable response | `unsupported_content_type` |
| 500 | Internal service error | `internal_error` |
| 503 | API keys are missing from server configuration | `service_unavailable` |
| 504 | Upstream request timed out | `upstream_timeout` |

## Deployment

Serve `index.php` through a PHP 8.4+ web server over HTTPS and keep the `src/` directory alongside it. Pass the `Authorization` header through to PHP and supply one or more comma-separated keys in `LINKMETA_API_KEYS`. Generate each deployment key with `php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'`. Use a separate key for each integration so you can revoke or rotate it independently.

LinkMeta connects directly to validated public HTTP or HTTPS addresses and checks each redirect before following it. It allows up to five redirects, caps the decoded body at 2 MiB, and uses a 10-second fetch budget across redirects. DNS lookups also depend on the operating system resolver's timeout. If you expose the endpoint publicly, apply rate limits at your reverse proxy and use outbound firewall rules to restrict access to internal networks.

## Tests

```sh
php -d error_reporting=E_ALL tests/run.php
```

The tests use local HTML fixtures and simulated upstream responses, so the suite runs offline. GitHub Actions runs it on PHP 8.4, 8.5, and 8.6.

## License

LinkMeta is released under the GNU General Public License, version 3. See [LICENSE](LICENSE). The demo photograph is credited to the Earth Science and Remote Sensing Unit at [NASA Johnson Space Center](https://images.nasa.gov/details/iss052e004998).

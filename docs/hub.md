# The connection with geckox.net

The full contract for every tool is `docs/online-tools.md` in the repository of the shop. This page says what this app does with it. Product code: `geckox-salon`.

## Settings

| `.env` | Meaning |
|---|---|
| `HUB_URL` | the shop, `https://geckox.net` |
| `SALON_TOOL_SECRET` | the same long random text here and in the `.env` of the shop. Without it nobody signs in as owner |
| `APP_URL` | with the folder, `https://geckox.net/salon` |

Every call between the servers is signed with HMAC-SHA256 over direction, path, time and body, and is valid for 60 seconds (`App\Services\Hub::signature`).

## Signing in

`/login` sends the owner to the shop (Google, Facebook or e-mail there), which sends them back to `/sso` with a code that works once. Somebody who has no salon yet is led to the first setup, which is a page of the shop: it asks here for its fields (`site/setup`) and sends the answers (`site/setup/save`).

## What the shop calls (`routes/hub.php`)

| Path under `/site/` | What it does |
|---|---|
| `setup`, `setup/save` | kind of business and address; opens the salon with its list of services |
| `access-changed` | the package is asked again at the next click |
| `sign-out` | ends the sessions of the owner's account. Devices with a PIN stay |
| `face` | name, pictures and colours for the pages of the shop |
| `admin/branding`, `…/save`, `…/back` | Branding page of the super admin: names, browser titles, `main` and `accent` (words must be readable, else 422), ready `themes`, `font` and `font_en`, pictures. `Look` holds the choices. The name and icon on a home screen are part of the APK: run the workflow "phone app" again after a change. It counts for every salon at once |
| `admin/channels`, `…/save` | the switch, the packages and the monthly number of each channel, and the same for booking by voice and the forecast (`extras`) with the key of the AI account in `carriers.ai` |
| `admin/report` | messages and cost by salon, channel and month |

## The package

`access.plan`, `status` and `entitlements` come from the License Panel through the shop. They are asked again after 15 minutes. When the shop is silent, the last answer counts until its own end date. A number that is missing means not allowed, `null` means no limit.

| Entitlement | Used for |
|---|---|
| `max_staff` | active people of the salon |
| `bridal` | bridal files and home service. Without it old files can still be read, paid and billed |
| `storage_gb` | the room for pictures |
| `max_branches` | open branches of the salon |

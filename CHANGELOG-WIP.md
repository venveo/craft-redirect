# Redirect Changelog

## Unreleased

### Fixed

- Fixed a 404 on the site root, such as a `POST /` with an unknown action, redirecting to the first static redirect's destination. Static redirects now match the requested URI exactly, so a URI containing `*`, a comma or a leading `not ` no longer matches other redirects either.

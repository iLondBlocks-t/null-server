# NULL design notes

## Restart rule (owner: main agent, 2026-12-07)
Restart freely when the server is empty or only **iLondAgent** is online.
iLondAgent is the pipeline agent's persistent test emulator, not the user;
it rejoins about a minute after a restart. Hold the restart if any other name
is online (the user is **iLondBlocks**).

## Test account
iLondAgent appears in NULLCore stats, player profiles and event logs.
NULLMetrics (when built) must exclude or flag it as a test account.

## Host facts learned
- Genisys source plugins get their own folder as data folder:
  /plugins/<Name>/ holds null.db, logs/, backups/, copied resources.
- Panel file API: a missing file returns the /resources stats JSON with 200.
  Missing-file detection: response starts with {"object":"stats".
- plugin.yml scalars containing a colon must be quoted or ext-yaml fails
  (PluginDescription loadMap boolean error).
- Panel download endpoint: GET /files/download?file=... returns a signed URL;
  handy for pulling null.db for verification.

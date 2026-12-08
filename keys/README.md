Signing keys live here and are git-ignored. Create them with:

    php bin/generate-keypair.php

- `private.key`: Ed25519 secret key (base64). Server only, chmod 600, never commit or share.
- `public.key`: Ed25519 public key (base64). Embed it in the TST MCP plugin.

# The PDF plugin's dev image, ghcr.io/performant-web/wp-dev-pdf (#19): the
# shared base (cm-dev) plus the one system tool only this plugin needs,
# poppler-utils (pdftotext, pdffonts), for the PDF tests (tests/phpunit/PdfText.php).
# Images are layered, not forked (factory#292): nothing else goes in here.
# Composer libraries never do: vendor-prefixed/ is committed.
#
# One stage per setup in pins.env, built with --target <setup>. Each FROM
# names the setup's tag and the digest it was pinned at; Dependabot (docker
# ecosystem) moves the digest when the base's tag moves. most-common is last,
# so a build without --target gets it.

FROM ghcr.io/performant-web/cm-dev:oldest-supported@sha256:943b9b11a73480930107ea16b34d319354c66bd6a856e6d8dd52ffdbeeaf41d9 AS oldest-supported
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:newest@sha256:972f130a6bc72bf6ea601de7871dfc35a660351a12acf8bd4a275262e2c7e3ed AS newest
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:most-common@sha256:3383092d21b8edcdd63fca6f82a0db2e43135915bdf7dd0b1bbc1739ec5a6210 AS most-common
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

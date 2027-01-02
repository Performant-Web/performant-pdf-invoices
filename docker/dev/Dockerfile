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

FROM ghcr.io/performant-web/cm-dev:oldest-supported@sha256:1d579a10aac9b829f55b094a2260d833e98ae5671d6f7b632fdc93cc879d6fc9 AS oldest-supported
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:newest@sha256:e2563b3040070b81911c955344cd42b45cbf4441682f151f9acfc17c33d1f695 AS newest
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:most-common@sha256:da6021416bb31aed7c6e244f4b137f44e31a4b9b4d39a1d82773f7e517be8298 AS most-common
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

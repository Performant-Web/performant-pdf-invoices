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

FROM ghcr.io/performant-web/cm-dev:oldest-supported@sha256:3590798ca89169c16e766008e8cb47eedf2f7b05d6cb3c9089c66eaa45142640 AS oldest-supported
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:newest@sha256:3fc4b1e115468382925373383109bd3e2b6d3f3d1694e3facf1bb63e31415dba AS newest
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

FROM ghcr.io/performant-web/cm-dev:most-common@sha256:2e08932b704b225be6f963bdebbcb937ed0317e50dc761f68ac93b9884797153 AS most-common
RUN apt-get update \
	&& apt-get install -y --no-install-recommends poppler-utils \
	&& rm -rf /var/lib/apt/lists/*

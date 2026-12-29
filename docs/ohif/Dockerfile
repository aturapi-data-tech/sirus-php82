# OHIF di luar Orthanc, disajikan di /ohif supaya bisa dibuka lewat SIRUS (Pengaturan Integrasi > Alamat OHIF).
# Image resmi disajikan di "/", jadi alamat berkasnya diganti menjadi "/ohif/". Ganti versi = uji ulang EKG, PDF, dan rontgen.
# Enam warna EKG DICOM di kode OHIF dibuat membaca pilihan Kertas EKG di app-config.js.
FROM ohif/app:v3.14.0
COPY nginx.template /usr/src/default.conf.template
COPY app-config.js /usr/share/nginx/html/app-config.js
USER root
RUN set -e; cd /usr/share/nginx/html; jumlah=0; \
    for berkas in *.js.gz *.css.gz; do \
      if zcat "$berkas" | grep -qE '__webpack_require__\.p = "/";|url\(/static/'; then \
        zcat "$berkas" | sed 's#__webpack_require__\.p = "/";#__webpack_require__.p = "/ohif/";#; s#url(/static/#url(/ohif/static/#g' | gzip > /tmp/hasil.gz; \
        cat /tmp/hasil.gz > "$berkas"; jumlah=$((jumlah+1)); \
      fi; \
    done; \
    test "$jumlah" -gt 0; \
    jumlah=0; \
    for berkas in *.js.gz; do \
      if zcat "$berkas" | grep -q 'const ECG_RENDERING_COLORS = {'; then \
        zcat "$berkas" | sed -E "/const ECG_RENDERING_COLORS = \{/,/\};/s/^( *)([a-zA-Z]+): ('#[0-9a-f]+'),/\1get \2() { return globalThis.warnaEkg?.('\2') ?? \3; },/" | gzip > /tmp/hasil.gz; \
        test "$(zcat /tmp/hasil.gz | grep -c 'globalThis.warnaEkg')" -eq 6; \
        cat /tmp/hasil.gz > "$berkas"; jumlah=$((jumlah+1)); \
      fi; \
    done; \
    test "$jumlah" -gt 0; \
    sed -i -E "s#(href|src|content)=\"/#\1=\"/ohif/#g; s#PUBLIC_URL = '/'#PUBLIC_URL = '/ohif/'#g" index.html; \
    sed -i 's#"/assets/#"/ohif/assets/#g' manifest.json; \
    grep -q '"/ohif/app-config.js"' index.html; \
    rm -f /tmp/hasil.gz index.html.gz app-config.js.gz; \
    mkdir -p /srv; ln -s /usr/share/nginx/html /srv/ohif; chown -R nginx:nginx /usr/share/nginx/html
USER nginx

// Data diambil dari /dicom-web di alamat yang sama dengan halamannya, yaitu SIRUS.
window.config = {
  routerBasename: '/ohif',
  extensions: [],
  modes: [],
  showStudyList: false,
  defaultDataSourceName: 'orthanc',
  dataSources: [{
    namespace: '@ohif/extension-default.dataSourcesModule.dicomweb',
    sourceName: 'orthanc',
    configuration: {
      friendlyName: 'Orthanc',
      name: 'orthanc',
      qidoRoot: '/dicom-web',
      wadoRoot: '/dicom-web',
      wadoUriRoot: '/dicom-web',
      imageRendering: 'wadors',
      thumbnailRendering: 'wadors',
      enableStudyLazyLoad: true,
      supportsFuzzyMatching: false,
      supportsWildcard: true,
      singlepart: 'bulkdata,video,pdf',
      bulkDataURI: { enabled: true, relativeResolution: 'studies' },
      omitQuotationForMultipartRequest: true,
    },
  }],
};

// Kertas EKG DICOM: pilihan warna per browser. OHIF memanggil warnaEkg() setiap menggambar EKG (lihat Dockerfile).
(() => {
  const KUNCI_PILIHAN = 'sirus.kertasEkg';
  const KERTAS_BAWAAN = 'merahMuda';
  const daftarKertas = {
    merahMuda: {
      nama: 'Merah muda',
      warna: { background: '#ffffff', gridMinor: '#f9d5d5', gridMajor: '#ec9a9a', baseline: '#f3c1c1', trace: '#000000', label: '#1f2937' },
    },
    gelap: {
      nama: 'Gelap',
      warna: { background: '#000000', gridMinor: '#3f0000', gridMajor: '#7f0000', baseline: '#7f4c00', trace: '#ffffff', label: '#ffff00' },
    },
    hitamPutih: {
      nama: 'Hitam putih',
      warna: { background: '#ffffff', gridMinor: '#dedede', gridMajor: '#a3a3a3', baseline: '#c4c4c4', trace: '#000000', label: '#1f2937' },
    },
  };

  let kertasTerpilih = KERTAS_BAWAAN;
  try {
    const pilihanTersimpan = localStorage.getItem(KUNCI_PILIHAN);
    if (Object.hasOwn(daftarKertas, pilihanTersimpan)) kertasTerpilih = pilihanTersimpan;
  } catch {
    // Penyimpanan browser diblokir: pakai kertas bawaan.
  }

  let pilihanSudahTampil = false;
  const tampilkanPilihan = () => {
    const gaya = document.createElement('style');
    gaya.textContent = `
      #kertas-ekg { position: fixed; top: 9px; right: 250px; z-index: 40; display: flex; align-items: center; gap: 6px; color: #fff; font: 13px Inter, sans-serif; }
      #kertas-ekg select { height: 30px; padding: 0 6px; border: 1px solid #3a5fa8; border-radius: 4px; background: #041c4a; color: #fff; font: inherit; }
      @media (max-width: 1250px) { #kertas-ekg { top: auto; right: auto; bottom: 8px; left: 8px; } }`;

    const labelPilihan = document.createElement('label');
    labelPilihan.id = 'kertas-ekg';
    labelPilihan.append('Kertas EKG');

    const pilihanKertas = document.createElement('select');
    for (const [kode, kertas] of Object.entries(daftarKertas)) {
      pilihanKertas.add(new Option(kertas.nama, kode, false, kode === kertasTerpilih));
    }
    pilihanKertas.addEventListener('change', () => {
      try {
        localStorage.setItem(KUNCI_PILIHAN, pilihanKertas.value);
      } catch {
        return;
      }
      location.reload();
    });

    labelPilihan.append(pilihanKertas);
    document.head.append(gaya);
    document.body.append(labelPilihan);
  };

  // Dipanggil hanya saat EKG digambar, jadi pilihan tidak muncul di rontgen, USG, atau PDF.
  window.warnaEkg = (bagian) => {
    if (!pilihanSudahTampil) {
      pilihanSudahTampil = true;
      tampilkanPilihan();
    }
    return daftarKertas[kertasTerpilih].warna[bagian];
  };
})();

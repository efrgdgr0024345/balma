// Use BALMA's current calculated features, including edits and restored projects.
(() => {
  function sendPlots() {
    if (typeof hasManualVegEdits === 'function' && hasManualVegEdits()) {
      alert('Select Update vegetation plots to apply your brush edits before planning.');
      return;
    }
    const features = lastVegGeo?.features;
    if (!features?.length) {
      alert('Calculate or load vegetation plots before opening the drone planner.');
      return;
    }
    const used = new Set(features.map(f => Number(f.properties?.plotNumber)).filter(n => n > 0));
    let next = 1;
    const plots = features.map(({properties, geometry}) => {
      let number = Number(properties?.plotNumber);
      if (!Number.isInteger(number) || number < 1) {
        while (used.has(next)) next++;
        number = next++;
      }
      return {number, classification: String(properties?.classification || 'Vegetation').slice(0, 100),
        geometry: {type: geometry?.type, coordinates: geometry?.coordinates}};
    });
    const payload = JSON.stringify({version: 1, basemap: imageryUrl, plots});
    if (plots.length > 100 || new Blob([payload]).size > 1048576) {
      alert('This survey exceeds 100 plots or 1 MB. Split the assessment before planning.');
      return;
    }
    // Keep coordinates out of URLs and browser history. No PIN, photos or project IDs.
    const form = document.createElement('form');
    form.method = 'post';
    form.action = 'https://easyai.com.au/droneAPI/loader.php?app=1&balma=receive';
    form.target = '_blank';
    form.rel = 'noopener noreferrer';
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'survey';
    input.value = payload;
    form.append(input);
    document.body.append(form);
    form.submit();
    form.remove();
  }
  document.querySelectorAll('[data-drone-plan]').forEach(button => button.addEventListener('click', sendPlots));
})();

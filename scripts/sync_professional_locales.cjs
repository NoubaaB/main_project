const fs = require('fs');

const translations = {
  en: {
    table: 'Table',
    chart: 'Chart'
  },
  es: {
    table: 'Tabla',
    chart: 'Gráfico'
  },
  fr: {
    table: 'Tableau',
    chart: 'Graphique'
  }
};

const targets = [
  { lang: 'en', files: ['locals/en.json', 'resources/js/locales/en/app.json'] },
  { lang: 'es', files: ['locals/es.json', 'resources/js/locales/es/app.json'] },
  { lang: 'fr', files: ['locals/fr.json', 'resources/js/locales/fr/app.json'] },
];

targets.forEach(({ lang, files }) => {
  const dict = translations[lang];
  files.forEach(file => {
    if (fs.existsSync(file)) {
      const json = JSON.parse(fs.readFileSync(file, 'utf8'));
      let modified = false;
      for (const [k, v] of Object.entries(dict)) {
        if (!json[k]) {
          json[k] = v;
          modified = true;
        }
      }
      if (modified) {
        fs.writeFileSync(file, JSON.stringify(json, null, 4), 'utf8');
        console.log(`Updated ${file}`);
      }
    }
  });
});

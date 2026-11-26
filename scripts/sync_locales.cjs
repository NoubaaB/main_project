const fs = require('fs');

const translations = {
  en: {
    latest_messages: 'Latest messages',
    quick_prompt_charges: 'Show monthly charges breakdown by category',
    quick_prompt_fish: 'List fish families and recent reception batches',
    quick_prompt_stock: 'Check available stock in warehouses',
    quick_prompt_shippings: 'Show recent shippings and client balances',
    quick_prompt_workforce: 'Workforce attendance and corporals status',
  },
  es: {
    latest_messages: 'Últimos mensajes',
    quick_prompt_charges: 'Mostrar desglose mensual de gastos por categoría',
    quick_prompt_fish: 'Listar familias de peces y lotes de recepción recientes',
    quick_prompt_stock: 'Consultar existencias disponibles en almacenes',
    quick_prompt_shippings: 'Mostrar envíos recientes y saldos de clientes',
    quick_prompt_workforce: 'Asistencia de mano de obra y estado de capataces',
  },
  fr: {
    latest_messages: 'Derniers messages',
    quick_prompt_charges: 'Afficher la répartition mensuelle des charges par catégorie',
    quick_prompt_fish: 'Lister les familles de poissons et les lots de réception récents',
    quick_prompt_stock: 'Vérifier le stock disponible dans les entrepôts',
    quick_prompt_shippings: 'Afficher les expéditions récentes et les soldes clients',
    quick_prompt_workforce: 'Présence des ouvriers et statut des caporaux',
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

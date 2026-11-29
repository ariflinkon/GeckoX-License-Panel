/**
 * GeckoX admin theme (fresh mint / green, Poppins). Rebuild public/assets/app.css after changing PHP views:
 *   npx tailwindcss@3.4 -c assets-src/tailwind.config.js -i assets-src/app.css -o public/assets/app.css --minify
 * (run from the application folder).
 */
module.exports = {
  content: ['./app/**/*.php', './public/**/*.php'],
  // gx-* components are sometimes built in PHP ('gx-btn-' . $kind): always keep them.
  safelist: [{ pattern: /^gx-/ }],
  theme: {
    extend: {
      colors: {
        gx: {
          green: '#0F7A5E',   // primary: Create/Save buttons, links, active icons (white text passes WCAG AA)
          accent: '#1BAE70',  // brand green: logo, highlights, active badges, charts
          bright: '#14C783',  // logo mark and small decorative accents
          forest: '#0C5E4A',  // hover for primary buttons and links
          mint: '#E3F7EC',    // active sidebar item, subtle highlights, light tags
          canvas: '#F3FAF6',  // page background (with a soft mint gradient)
          line: '#DCEBE3',    // dividers and borders
          ink: '#13201A',     // primary text and headings
          muted: '#5E7068',   // labels, helper text, inactive icons
          danger: '#DC2626',  // Delete buttons and delete confirmations only
        },
      },
      fontFamily: {
        sans: ['Poppins', '"Hind Siliguri"', '"Noto Sans Bengali"', 'ui-sans-serif', 'system-ui', '"Segoe UI"', 'Roboto', 'Arial', 'sans-serif'],
      },
      boxShadow: {
        soft: '0 1px 2px rgba(15, 80, 55, 0.04), 0 10px 30px -18px rgba(15, 80, 55, 0.22)',
        lift: '0 2px 4px rgba(15, 80, 55, 0.06), 0 18px 40px -20px rgba(15, 80, 55, 0.35)',
      },
    },
  },
  plugins: [],
};

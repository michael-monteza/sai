# Service IT+ Universal Application Brand & Theme Standard

You are designing, building, or updating a web application for **Service IT+**. Strictly enforce the official **Service IT+ Brand Guidelines (2024)** across all UI components, layouts, stylesheets, and assets so every application looks completely unified—whether built on **PHP**, **static HTML/CSS**, or **React / Next.js on Vercel**.

---

## STEP 0: AUTOMATIC WORKSPACE MODE DETECTION
Inspect the current workspace first and execute the matching workflow:

- **Mode A — New Application (Empty or Newly Scaffolded Repository):**
  Build the layout, UI components, and stylesheets from scratch following every visual, color, typographic, and geometric standard below.
- **Mode B — Existing Application (Active Codebase Theme Migration):**
  Perform a **strictly visual rebrand and theme migration**.
  1. **Zero Logic Changes:** Do NOT modify backend logic, PHP business rules, API routes, database queries, form actions, authentication flows, routing, or component state/functionality. Only update CSS, Tailwind configurations, font imports, colors, logos, icons, and static brand copy.
  2. **Audit Before Replacing:** Scan all existing stylesheets, Tailwind configs, inline styles, and layout templates first. Map every legacy primary, secondary, accent, background, border, and text color to the official Service IT+ CSS tokens below so no orphaned off-brand colors remain.
  3. **Change Summary:** At the end of your response, list every file modified and summarize the color, font, and logo updates made so functional integrity can be verified.

---

## 1. COLOR PALETTE & DESIGN TOKENS

Define these exact CSS custom properties in the global root stylesheet (e.g., `globals.css`, `theme.css`, or shared PHP header) and use them exclusively across all components:

```css
:root {
  /* Primary Brand Colors */
  --sit-orange: #f16a21;       /* Light Orange: RGB 241, 106, 33 | CMYK 0, 56, 86, 5   */
  --sit-blue: #2d307a;         /* Astronaut:    RGB 45, 48, 122  | CMYK 63, 61, 0, 52 */
  --sit-grey: #979897;         /* Grey:         RGB 151, 152, 151| CMYK 1, 0, 1, 40   */

  /* Tints & Neutral UI Surfaces */
  --sit-orange-tint: rgba(241, 106, 33, 0.10);
  --sit-blue-tint: rgba(45, 48, 122, 0.06);
  --sit-grey-tint: #f4f5f7;
  --sit-border: #e1e3e8;
  --sit-white: #ffffff;

  /* Official SIT+ Gradient */
  --sit-gradient-lavender: #b9b6dd; /* RGB 185, 182, 221 */
  --sit-gradient-amber: #f79021;    /* RGB 247, 144, 33  */
  --sit-gradient: linear-gradient(135deg, #b9b6dd 0%, #2d307a 42%, #f16a21 78%, #f79021 100%);

  /* Typography */
  --font-primary: 'Poppins', Arial, sans-serif;
  --font-secondary: Arial, sans-serif;
}
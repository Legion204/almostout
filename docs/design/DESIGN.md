# AlmostOut design: blueberry and apricot

## Which file wins
1. DESIGN-BRIEF.md (the original brief): features, wording, rules
2. This file
3. prototype.css and the HTML files: colours, layout, components, states
Names, orders, counts and coupon codes are sample data. Use real plugin data
and keep the plugin's existing text strings where they exist.
Each HTML file holds several states, marked with "STATE" comments.

## Main rules
- Blueberry is for actions, links and switches. Apricot is decoration only
  (jars, selected tab line, highlights) and is never a text colour.
- Status always has an icon and text.
- Primary button: one main action per area; "Send email now" in rows.
- Phone: list rows become blocks with status and actions always visible.
- Settings: a sidebar (two columns of links above the page on phones) shows one
  section at a time. All sections stay in ONE form, so saving saves everything.
  Without JavaScript they show one under another. After saving, the section in
  use opens again; a section with a field error opens first.
- "Send test email" has its own form and never saves the settings.
- The settings preview (set-prev) is optional and not built. Ask before building
  it. Sections without it have the class "solo".
- data-go attributes are for the prototype only. Remove them.
- Product field: use WooCommerce's own field markup, not the sample styles.
- Emails: use the shop's WooCommerce base colour for the button, with
  readable text on it. Header and footer come from WooCommerce.
- Unsubscribe page: let the shop theme style it.
- If messaging costs are unknown, check what the plugin does today before
  using the wording in the sample.

## Technical
- PHP templates, plain CSS, minimal plain JavaScript. No build step.
- Nothing loads from outside. Print icons.svg once per AlmostOut page.
- Load CSS and JS only on AlmostOut screens. Keep every rule scoped to
  .almostout-wrap, and check for clashes with short class names.
- Keep form actions, nonces, capability checks, hooks, field names,
  escaping and translation functions.
- Leave room for other plugins' notices under the page header.
- Test at 390px, with labels 40% longer, by keyboard, and with real data.

## Build order
1 tokens and shared components, 2 Due for refill, 3 Dashboard, 4 Customer,
5 Settings, 6 Record consent, product field, emails, unsubscribe page.
Stop after each step so the owner can check it.

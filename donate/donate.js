/**
 * The Stripe chooser (/contribute/support/, src/DonatePages.php): typing an amount into "Other amount" ticks
 * Other, so the form sends what was typed. Everything else works without this script.
 */
for (const form of document.querySelectorAll('form[data-donate-kind]')) {
  const box = form.querySelector('[data-donate-custom]');
  const other = form.querySelector('[data-donate-other]');
  if (!box || !other) continue;
  const pick = () => { if (box.value.trim() !== '') other.checked = true; };
  box.addEventListener('input', pick);
}

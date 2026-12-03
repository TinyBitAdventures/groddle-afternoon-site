// The page-not-found street's one bit of play (src/Lost.php draws everything else): a mystery
// quoin floats by the barricade; grab it and it pops "+1 sense of direction" (mystery quoins pay
// nothing in Ur), then comes back a while later. Without this script the quoin stays hidden.
export const POP = '+1 sense of direction';

export function mountLost(root = document.querySelector('.lost')) {
  const quoin = root?.querySelector('.lost-quoin');
  const stage = root?.querySelector('.lost-stage');
  if (!quoin || !stage) return null;
  const said = root.querySelector('[data-lost-said]');
  quoin.hidden = false;
  quoin.addEventListener('click', () => {
    if (quoin.classList.contains('is-got')) return;
    quoin.classList.add('is-got');
    quoin.setAttribute('aria-disabled', 'true');
    const pop = document.createElement('span');
    pop.className = 'lost-pop';
    pop.textContent = POP;
    pop.setAttribute('aria-hidden', 'true');
    pop.style.left = `${quoin.offsetLeft + quoin.offsetWidth / 2}px`;
    pop.style.bottom = `${stage.offsetHeight - quoin.offsetTop + 10}px`;
    stage.append(pop);
    if (said) said.textContent = POP;
    setTimeout(() => pop.remove(), 1700);
    setTimeout(() => { quoin.classList.remove('is-got'); quoin.removeAttribute('aria-disabled'); }, 8000);
  });
  return { quoin };
}

if (typeof document !== 'undefined') mountLost();

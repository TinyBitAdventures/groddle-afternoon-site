/* The films (/films/): a button with data-t plays the film from there. */
const film = document.querySelector('[data-film]');
document.addEventListener('click', (event) => {
  const button = event.target.closest('[data-t]');
  if (!button || !film) return;
  film.currentTime = Number(button.dataset.t);
  film.scrollIntoView({ block: 'center' });
  film.play();
});

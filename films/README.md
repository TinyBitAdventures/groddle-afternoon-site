# The films

`/films/` lists them, `/films/<name>/` is each one's page (`src/FilmsPage.php`).

- `<name>.html`: the page's words. `{{file}}` is a file of that film in uploads.
- `films.css`, `films.js`, `fonts.css`: their look. Comic Neue and Reggae One are under the SIL Open Font License.

The films and their pictures are not in this repository. They go in `wp-content/uploads/films/<name>/`, and a film whose
`<name>.mp4` is not there is not on the site at all: no page, and no place in the list. Putting the files up is what publishes it.

const fs = require('node:fs');
const path = require('node:path');
const {loadBrowserScripts, projectRoot} = require('./load-browser-script');

function loadAlbumScript(relativePath, globals = {}) {
    const commonPath = 'public/js/albums-common.js';
    const scripts = [];

    if (fs.existsSync(path.join(projectRoot, commonPath))) {
        scripts.push(commonPath);
    }

    if (relativePath === 'public/js/album-collections.js' ||
        relativePath === 'public/js/album-init.js') {
        scripts.push('public/js/sticky-breadcrumb.js');
    }
    if (relativePath === 'public/js/album.js' ||
        relativePath === 'public/js/album-collections.js') {
        scripts.push('public/js/download-terms.js');
    }
    scripts.push(relativePath);
    return loadBrowserScripts(scripts, globals);
}

module.exports = {
    loadAlbumScript
};

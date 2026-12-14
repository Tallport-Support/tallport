/**
 * The conversation page: links in messages.
 * (The rest is the browser app's: public/js/app.)
 */

// Links in messages open in a new tab.
document.addEventListener('click', function (e) {
	var link = e.target.closest && e.target.closest('.thread-content a[href]');
	if (link) {
		link.target = '_blank';
	}
});

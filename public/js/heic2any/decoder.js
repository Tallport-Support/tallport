/**
 * heic2any's decoder as a worker of its own (public/js/attachments.js): the library, as published,
 * makes it from text in a blob: worker, which has the page's CSP; from a file it has none. What it
 * would give that worker runs here.
 */
(function () {
	var text = null;
	var NativeBlob = self.Blob;
	self.window = self;
	self.Blob = function (parts) {
		text = parts[0];
	};
	self.URL.createObjectURL = function () {
		return '';
	};
	self.Worker = function () {};
	importScripts('heic2any.min.js');
	self.Blob = NativeBlob;
	(0, eval)(text);
})();

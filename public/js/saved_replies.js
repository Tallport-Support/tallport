/**
 * Saved replies: the settings pages. (The editor's picker is the app's: public/js/app/composer.js.)
 */

// Settings » Saved Replies: drag to change the order of a level.
document.addEventListener('alpine:init', function() {
	window.Alpine.data('tallportSavedRepliesOrder', function(mailbox_id) {
		return {
			init: function() {
				var list = this.$el;
				if (typeof(sortable) == "undefined") {
					return;
				}
				sortable(list, {
					items: 'li',
					handle: '.saved-reply-handle',
					forcePlaceholderSize: true
				});
				list.addEventListener('sortupdate', function(e) {
					var parent_id = e.detail.item.getAttribute('data-parent-id');
					var ids = [];
					list.querySelectorAll('.saved-reply-item[data-parent-id="'+parent_id+'"]').forEach(function(item) {
						ids.push(item.getAttribute('data-saved-reply-id'));
					});
					Tallport.post(laroute.route('saved_replies.ajax'), {
						action: 'sort',
						mailbox_id: mailbox_id,
						saved_replies: ids
					}).then(function() {
						// Children follow their category.
						window.location.reload();
					});
				});
			}
		};
	});
});

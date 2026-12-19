/* Reqad: the Unsubscribe bar of a mailing list message (reqad_unsubscribe.php). */

rcube_webmail.prototype.reqad_unsubscribe = function () {
    var self = this,
        u = this.env.reqad_unsub,
        text;

    if (!u || !u.way) {
        return false;
    }
    text = this.get_label('reqad_unsubscribe.confirm_' + u.way).replace('$to', u.to || '');

    this.confirm_dialog($('<p>').text(text), 'reqad_unsubscribe.unsubscribe', function () {
        if (u.way == 'link') {
            self.reqad_unsubscribe_open(u.link);
            self.reqad_unsubscribe_bar(self.get_label('reqad_unsubscribe.pageopened'), '');
            return;
        }
        self.http_post('plugin.reqad_unsubscribe', { _uid: self.env.uid, _mbox: self.env.mailbox },
            self.set_busy(true, 'loading'));
    }, { title: this.get_label('reqad_unsubscribe.title') }); // show_popup_dialog uses options.title as it is

    return false;
};

// only the sender's own http(s) page, in a new tab that cannot reach this one
rcube_webmail.prototype.reqad_unsubscribe_open = function (url) {
    if (url && /^https?:\/\//i.test(url)) {
        window.open(url, '_blank', 'noopener,noreferrer');
    }
};

// the bar shows the outcome; a page link stays when the sender's server said no
rcube_webmail.prototype.reqad_unsubscribe_bar = function (text, link) {
    var bar = $('#reqad-unsubscribe');

    bar.find('a').remove();
    bar.find('span').first().text(text);
    if (link && /^https?:\/\//i.test(link)) {
        bar.append(' ', $('<a>').attr({ href: link, target: '_blank', rel: 'noopener noreferrer' })
            .addClass('btn btn-primary btn-sm')
            .text(this.get_label('reqad_unsubscribe.openpage')));
    }
};

if (window.rcmail) {
    rcmail.addEventListener('plugin.reqad_unsubscribe_done', function (r) {
        r = r || {};
        rcmail.reqad_unsubscribe_bar(r.message || '', r.ok ? '' : r.link);
        rcmail.display_message(r.message || '', r.ok ? 'confirmation' : 'error');
    });
}

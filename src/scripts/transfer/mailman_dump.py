# Reqad: read Mailman 2 lists on the OLD server (cPanel's Mailman, or a
# stock Mailman 2.1) and print them as one JSON document - nothing is
# changed there. Run by Reqad over ssh with Mailman's own python, the script
# on stdin:
#
#   <mailman python> - <mailman prefix> [<list id>...] < mailman_dump.py
#
# (app/functions/mailing_lists.php, mailing_list_mailman_read()). Python 2.6+
# and 3.x: cPanel's Mailman "2.2.0" is a Python 3 port, older ones are 2.x.
# Only what Reqad's lists use is read; member passwords, the list's admin and
# moderator passwords and held messages are never read.
from __future__ import print_function

import json
import os
import sys
import time

PREFIX = sys.argv[1] if len(sys.argv) > 1 else '/usr/local/cpanel/3rdparty/mailman'
WANT = [a.lower() for a in sys.argv[2:]]

sys.path.insert(0, os.path.join(PREFIX, 'pythonlib'))
sys.path.insert(0, PREFIX)

try:
    from Mailman import mm_cfg, MailList, Utils, MemberAdaptor
    from Mailman import Errors
except Exception as e:      # not Mailman, or broken
    print(json.dumps({'error': 'Mailman cannot be read in %s: %s' % (PREFIX, e)}))
    sys.exit(0)

# what Reqad's lists have (the same names), plus what it does not do, so the
# importer can say what is left behind
CONFIG = (
    'real_name', 'description', 'info', 'owner', 'moderator', 'subject_prefix',
    'reply_goes_to_list', 'reply_to_address', 'first_strip_reply_to', 'msg_header', 'msg_footer',
    'max_message_size', 'max_num_recipients', 'require_explicit_destination', 'acceptable_aliases',
    'administrivia', 'default_member_moderation', 'member_moderation_action', 'member_moderation_notice',
    'generic_nonmember_action', 'nonmember_rejection_notice', 'forward_auto_discards', 'emergency',
    'max_days_to_hold', 'subscribe_policy', 'unsubscribe_policy', 'send_welcome_msg', 'welcome_msg',
    'send_goodbye_msg', 'goodbye_msg', 'admin_immed_notify', 'admin_notify_mchanges',
    'respond_to_post_requests', 'include_rfc2369_headers', 'include_list_post_header',
    'include_sender_header', 'bounce_processing', 'bounce_score_threshold', 'bounce_info_stale_after',
    'bounce_you_are_disabled_warnings', 'bounce_you_are_disabled_warnings_interval',
    'bounce_notify_owner_on_disable', 'bounce_notify_owner_on_removal',
    'bounce_unrecognized_goes_to_list_owner', 'archive', 'archive_private', 'advertised',
    'private_roster', 'new_member_options', 'preferred_language', 'web_page_url', 'host_name',
    'post_id', 'last_post_time', 'created_at',
    'accept_these_nonmembers', 'hold_these_nonmembers', 'reject_these_nonmembers',
    'discard_these_nonmembers', 'ban_list',
    # not carried; read only to be named
    'digestable', 'digest_is_default', 'from_is_list', 'dmarc_moderation_action',
    'header_filter_rules', 'bounce_matching_headers', 'filter_content', 'topics_enabled',
    'personalize', 'gateway_to_mail', 'gateway_to_news', 'anonymous_list', 'umbrella_list',
    'regular_include_lists', 'regular_exclude_lists', 'autorespond_postings', 'autorespond_admin',
    'autorespond_requests', 'obscure_addresses',
)

OPTIONS = (('moderate', 'Moderate'), ('ack', 'AcknowledgePosts'), ('not_metoo', 'DontReceiveOwnPosts'),
           ('nodupes', 'DontReceiveDuplicates'), ('conceal', 'ConcealSubscription'))


def plain(v, charset):
    """A value JSON can hold: bytes as text (the list's charset), tuples as lists."""
    if v is None or isinstance(v, (bool, int, float)):
        return v
    if isinstance(v, bytes):
        try:
            return v.decode(charset)
        except (LookupError, UnicodeDecodeError):
            return v.decode('latin-1')
    if sys.version_info[0] == 2 and isinstance(v, long):     # noqa: F821
        return int(v)
    if isinstance(v, (list, tuple, set)):
        return [plain(x, charset) for x in v]
    if isinstance(v, dict):
        return dict((plain(k, charset), plain(x, charset)) for k, x in v.items())
    try:
        return u'%s' % v if sys.version_info[0] > 2 else unicode(v)    # noqa: F821
    except Exception:
        return repr(v)


def stamp(t):
    """Mailman's (y, m, d) date tuples as epoch seconds, 0 = none."""
    try:
        if t and int(t[0]) > 1971:
            return int(time.mktime((int(t[0]), int(t[1]), int(t[2]), 0, 0, 0, 0, 0, -1)))
    except (TypeError, ValueError, IndexError):
        pass
    return 0


def pipermail(name):
    """[number, folder, Message-ID] of each page of the list's pipermail
    archive (<folder>/000123.html). Pipermail's numbers are not simply the
    mbox's order: a message whose page failed to be made has none, and a
    Message-ID sent twice has two - the importer gives each message the
    number its old link has. The page's own Message-ID is in its reply link
    (In-Reply-To=...) near the top."""
    import re
    try:
        from urllib.parse import unquote
    except ImportError:
        from urllib import unquote
    base = os.path.join(mm_cfg.PRIVATE_ARCHIVE_FILE_DIR, name)
    out = []
    try:
        folders = os.listdir(base)
    except OSError:
        return out
    for d in folders:
        p = os.path.join(base, d)
        if not os.path.isdir(p) or os.path.islink(p):
            continue
        for f in os.listdir(p):
            if len(f) != 11 or not f.endswith('.html') or not f[:6].isdigit():
                continue
            try:
                with open(os.path.join(p, f), 'rb') as h:
                    head = h.read(16384).decode('latin-1')
            except (IOError, OSError):
                continue
            m = re.search(r'In-Reply-To=([^"&>\s]*)', head)
            out.append([int(f[:6]), d, unquote(m.group(1)).strip() if m else None])
    out.sort()
    return out


def one(name):
    ml = MailList.MailList(name, lock=0)
    try:
        charset = Utils.GetCharSet(ml.preferred_language)
    except Exception:
        charset = 'utf-8'
    cfg = {}
    for k in CONFIG:
        if hasattr(ml, k):
            cfg[k] = plain(getattr(ml, k), charset)
    digest = set(ml.getDigestMemberKeys())
    members = []
    for key in ml.getMembers():
        m = {'address': plain(ml.getMemberCPAddress(key), charset), 'name': plain(ml.getMemberName(key) or '', charset),
             'digest': key in digest}
        for out, flag in OPTIONS:
            m[out] = bool(ml.getMemberOption(key, getattr(mm_cfg, flag)))
        m['status'] = int(ml.getDeliveryStatus(key))
        try:
            m['status_time'] = int(ml.getDeliveryStatusChangeTime(key) or 0)
        except Exception:
            m['status_time'] = 0
        info = ml.getBounceInfo(key)
        if info is not None:
            m['bounce'] = {'score': float(getattr(info, 'score', 0) or 0), 'date': stamp(getattr(info, 'date', None)),
                           'noticesleft': int(getattr(info, 'noticesleft', 0) or 0),
                           'lastnotice': stamp(getattr(info, 'lastnotice', None))}
        members.append(m)
    # waiting requests, only counted (they are not carried): request.pck is
    # {id: (kind, data)}, kinds 1 held post, 2 subscription, 3 unsubscription;
    # read as a file, as Mailman's own accessors need the list locked
    counts = {'held': 0, 'subscriptions': 0, 'unsubscriptions': 0}
    try:
        import pickle
        with open(os.path.join(ml.fullpath(), 'request.pck'), 'rb') as f:
            req = pickle.load(f) if sys.version_info[0] == 2 else pickle.load(f, encoding='latin-1')
        for v in req.values():
            if isinstance(v, tuple) and v:
                k = {1: 'held', 2: 'subscriptions', 3: 'unsubscriptions'}.get(v[0])
                if k:
                    counts[k] += 1
    except Exception:
        pass
    mbox = os.path.join(mm_cfg.PRIVATE_ARCHIVE_FILE_DIR, name + '.mbox', name + '.mbox')
    try:
        size = os.path.getsize(mbox)
    except OSError:
        mbox, size = '', 0
    return {'id': name, 'config': cfg, 'members': members, 'pending': counts,
            'archive_mbox': mbox, 'archive_bytes': size, 'pipermail': pipermail(name) if size else []}


def main():
    names = sorted(n.lower() for n in Utils.list_names())
    site = getattr(mm_cfg, 'MAILMAN_SITE_LIST', 'mailman').lower()
    out = {'version': getattr(mm_cfg, 'VERSION', ''), 'prefix': PREFIX, 'lists': [], 'errors': []}
    for n in names:
        if n == site or (WANT and n not in WANT):
            continue
        try:
            out['lists'].append(one(n))
        except Exception as e:
            out['errors'].append('%s: %s' % (n, e))
    for w in WANT:
        if w not in names:
            out['errors'].append('%s: there is no such list' % w)
    print(json.dumps(out))


main()

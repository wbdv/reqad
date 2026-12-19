<style>
	/* Email > Mailing Lists (templates/mailing-lists.php, mailing-list.php) */
	#ml-page .table td, #ml-page .table th { vertical-align: middle; }
	#ml-page .ml-sub { color: #656d77; font-size: 85%; }
	#ml-page tr[hidden] { display: none; }
	#ml-page .ml-tab-pane { border: 1px solid; border-color: transparent #dee2e6 #dee2e6 #dee2e6; background: #fff; box-shadow: rgba(35,46,60,.04) 0 2px 4px 0; }
	#ml-page .ml-acts { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: nowrap; white-space: nowrap; }
	#ml-page .ml-facts { display: flex; flex-wrap: wrap; gap: 6px 22px; color: #656d77; }
	#ml-page .ml-facts b { color: var(--tblr-body-color, #1d273b); font-weight: 600; }
	#ml-page .set-row { padding: 1rem 0; border-top: 1px solid rgba(98,105,118,.16); }
	#ml-page .set-row:first-child { border-top: 0; padding-top: 0; }
	#ml-page .set-label { font-weight: 600; padding-top: 2px; }
	#ml-page .set-hint { display: block; color: #656d77; font-size: 85%; margin-top: 3px; font-weight: 400; }
	#ml-page .set-row.changed .set-label { color: #206bc4; }
	#ml-page .ml-savebar { position: sticky; bottom: 0; z-index: 5; background: #fff; border-top: 1px solid rgba(98,105,118,.2); padding: 10px 16px; display: flex; gap: 12px; align-items: center; justify-content: flex-end; box-shadow: 0 -4px 12px rgba(0,0,0,.04); }
	#ml-page .ml-pat { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 4px 0; border-bottom: 1px solid rgba(98,105,118,.1); word-break: break-all; }
	#ml-page .ml-pat:last-child { border-bottom: 0; }
	#ml-page .ml-bulk { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
	#ml-page .ml-subj { max-width: 340px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	#ml-page .ml-check { width: 1%; }
	#ml-m-view .ml-hdrs dt { font-weight: 600; }
	#ml-m-view .ml-hdrs dd { margin-bottom: .3rem; word-break: break-word; }
	#ml-m-view pre { white-space: pre-wrap; word-break: break-word; font-size: 13px; max-height: 50vh; overflow: auto; background: #f8fafc; padding: 10px 12px; border-radius: 4px; margin: 0; }
	#ml-toasts { position: fixed; right: 18px; bottom: 18px; z-index: 2000; display: flex; flex-direction: column; gap: 8px; max-width: 460px; }
	#ml-toasts .alert { margin: 0; box-shadow: 0 6px 22px rgba(0,0,0,.12); background: #fff; }
</style>

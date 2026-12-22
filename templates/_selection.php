<?php $editable ??= false; ?>
<select class="selection" id="selection" aria-label="Selected songs">
  <option value="">Selected songs…</option>
  <option value="play">Play</option>
  <option value="add">Add to play queue</option>
  <option value="next">Play next</option>
  <option value="playlist">Add to playlist…</option>
  <?php if ($editable): ?><option value="remove">Remove from this playlist</option><?php endif; ?>
</select>
<dialog id="pldialog" class="pldialog">
  <form method="dialog">
    <h2>Add to playlist</h2>
    <div id="pllist" class="pllist"></div>
    <label>New playlist <input id="plnew" placeholder="Name" maxlength="255"></label>
    <label class="inline"><input type="checkbox" id="plshared"> Shared with other users</label>
    <menu><button value="cancel">Cancel</button><button id="plcreate" value="create">Create and add</button></menu>
  </form>
</dialog>

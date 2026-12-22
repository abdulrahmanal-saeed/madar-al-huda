-- Checks the user_progress rules with two made-up users, then undoes it all.
-- Run it as the database owner after the migration. It raises on the first
-- rule that does not hold, and changes nothing either way.
begin;

insert into auth.users (id, aud, role) values
  ('00000000-0000-4000-8000-00000000000a', 'authenticated', 'authenticated'),
  ('00000000-0000-4000-8000-00000000000b', 'authenticated', 'authenticated');

create function pg_temp.act_as(who text) returns void language plpgsql as $$
begin
  perform set_config('request.jwt.claims',
    case when who is null then '' else json_build_object('sub', who, 'role', 'authenticated')::text end, true);
end $$;

create function pg_temp.fails(statement text, why text) returns void language plpgsql as $$
begin
  begin
    execute statement;
  exception when others then return;
  end;
  raise exception 'should have been refused: %', why;
end $$;

select pg_temp.act_as('00000000-0000-4000-8000-00000000000a');
set local role authenticated;

do $$
declare left_out int; first_rev bigint; n int;
begin
  select count(*) into left_out from public.push_progress(
    '[{"kind":"note","item":"x","data":{"v":1},"changed_at":"2026-01-02T00:00:00Z"},
      {"kind":"note","item":"y","data":null,"changed_at":"2026-01-02T00:00:00Z"}]');
  assert left_out = 0, 'a first save takes everything';
  select rev into first_rev from public.user_progress where item = 'x';
  assert (select data is null from public.user_progress where item = 'y'), 'a removal is a row without data';

  select count(*) into left_out from public.push_progress(
    '[{"kind":"note","item":"x","data":{"v":0},"changed_at":"2026-01-01T00:00:00Z"}]');
  assert left_out = 1, 'an earlier change is refused and reported';
  assert (select data->>'v' from public.user_progress where item = 'x') = '1', 'and changes nothing';

  select count(*) into left_out from public.push_progress(
    '[{"kind":"note","item":"x","data":{"v":2},"changed_at":"2026-01-03T00:00:00Z"}]');
  assert left_out = 0, 'a later change is taken';
  assert (select rev from public.user_progress where item = 'x') > first_rev, 'and gets a new number';

  perform public.push_progress(
    '[{"kind":"note","item":"z","data":1,"changed_at":"2999-01-01T00:00:00Z"}]');
  assert (select changed_at < now() + interval '6 minutes' from public.user_progress where item = 'z'),
    'a clock far ahead does not win for ever';
end $$;

select pg_temp.fails(
  $q$insert into public.user_progress (user_id, kind, item, changed_at)
     values ('00000000-0000-4000-8000-00000000000b', 'note', 'x', now())$q$, 'a row for someone else');
select pg_temp.fails(
  $q$select public.push_progress(jsonb_build_array(jsonb_build_object(
     'kind', 'note', 'item', 'big', 'data', repeat('x', 70000), 'changed_at', now())))$q$, 'an item that is too large');
select pg_temp.fails($q$select public.push_progress('{}')$q$, 'something that is not a list');

-- The second user sees nothing of the first and cannot touch it.
select pg_temp.act_as('00000000-0000-4000-8000-00000000000b');
do $$
declare n int;
begin
  assert (select count(*) from public.user_progress) = 0, 'another user sees nothing';
  delete from public.user_progress; get diagnostics n = row_count;
  assert n = 0, 'another user removes nothing';
  update public.user_progress set data = '0'; get diagnostics n = row_count;
  assert n = 0, 'another user changes nothing';
  perform public.push_progress('[{"kind":"note","item":"x","data":"b","changed_at":"2026-01-01T00:00:00Z"}]');
  assert (select count(*) from public.user_progress) = 1, 'the same item is separate for each user';
end $$;

-- Nobody without an account gets in.
select pg_temp.act_as(null);
set local role anon;
select pg_temp.fails('select * from public.user_progress', 'reading without an account');
select pg_temp.fails($q$select public.push_progress('[]')$q$, 'saving without an account');
select pg_temp.fails('select public.delete_my_account()', 'deleting without an account');

-- Deleting an account leaves none of it, and all of the other.
set local role authenticated;
select pg_temp.act_as('00000000-0000-4000-8000-00000000000a');
select public.delete_my_account();
reset role;
do $$
begin
  assert not exists (select from auth.users where id = '00000000-0000-4000-8000-00000000000a'), 'the user is gone';
  assert not exists (select from public.user_progress
    where user_id = '00000000-0000-4000-8000-00000000000a'), 'with every row';
  assert (select count(*) from public.user_progress
    where user_id = '00000000-0000-4000-8000-00000000000b') = 1, 'and nothing else';
end $$;

rollback;
select 'user_progress rules hold' as result;

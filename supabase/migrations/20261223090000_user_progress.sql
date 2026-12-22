-- What a signed-in user chose to keep in their account: one row per item.
-- Everything here belongs to one user and goes when the account is deleted.
create table public.user_progress (
  user_id uuid not null default auth.uid() references auth.users (id) on delete cascade,
  kind text not null check (kind ~ '^[a-z_]{1,32}$'),
  item text not null check (char_length(item) between 1 and 200),
  -- Null once the user removed the item, so their other phone learns of it.
  data jsonb check (octet_length(data::text) <= 65536),
  -- When the user changed it, by their phone's clock.
  changed_at timestamptz not null,
  -- Order of arrival here: a phone asks for what came after the last it saw.
  rev bigint not null default 0,
  primary key (user_id, kind, item)
);

create index user_progress_rev on public.user_progress (user_id, rev);
create sequence public.user_progress_rev_seq owned by public.user_progress.rev;

alter table public.user_progress enable row level security;

create policy "own rows: read" on public.user_progress
  for select to authenticated using ((select auth.uid()) = user_id);
create policy "own rows: add" on public.user_progress
  for insert to authenticated with check ((select auth.uid()) = user_id);
create policy "own rows: change" on public.user_progress
  for update to authenticated
  using ((select auth.uid()) = user_id) with check ((select auth.uid()) = user_id);
create policy "own rows: remove" on public.user_progress
  for delete to authenticated using ((select auth.uid()) = user_id);

revoke all on public.user_progress from anon, authenticated;
grant select, insert, update, delete on public.user_progress to authenticated;
revoke all on sequence public.user_progress_rev_seq from anon, authenticated;

-- Numbers each change. One user's changes are numbered one after another, so
-- a phone never skips a change that was still being saved.
create function public.user_progress_number()
returns trigger
language plpgsql
security definer
set search_path = ''
as $$
begin
  perform pg_advisory_xact_lock(hashtextextended(new.user_id::text, 0));
  new.rev := nextval('public.user_progress_rev_seq');
  -- A phone with a wrong clock must not win over every later change.
  new.changed_at := least(new.changed_at, now() + interval '5 minutes');
  return new;
end;
$$;
revoke execute on function public.user_progress_number() from public, anon, authenticated;

create trigger user_progress_number
  before insert or update on public.user_progress
  for each row execute function public.user_progress_number();

-- Far above what years of use need; it only stops a runaway client.
create function public.user_progress_limit()
returns trigger
language plpgsql
security definer
set search_path = ''
as $$
begin
  if exists (
    select 1 from (select distinct user_id from added) as who
    where (select count(*) from public.user_progress p where p.user_id = who.user_id) > 50000
  ) then
    raise exception 'too many items' using errcode = '54000';
  end if;
  return null;
end;
$$;
revoke execute on function public.user_progress_limit() from public, anon, authenticated;

create trigger user_progress_limit
  after insert on public.user_progress
  referencing new table as added
  for each statement execute function public.user_progress_limit();

-- Saves changes; the later change of an item stays. Returns the items that
-- were not saved because the account already holds a later change.
create function public.push_progress(changes jsonb)
returns table (kind text, item text)
language plpgsql
security invoker
set search_path = ''
as $$
#variable_conflict use_column
begin
  if jsonb_typeof(changes) is distinct from 'array' or jsonb_array_length(changes) > 500 then
    raise exception 'expected a list of at most 500 changes' using errcode = '22023';
  end if;
  return query
    with incoming as (
      select distinct on (c.kind, c.item)
        c.kind, c.item, nullif(c.data, 'null'::jsonb) as data, c.changed_at
      from jsonb_to_recordset(changes)
        as c (kind text, item text, data jsonb, changed_at timestamptz)
      order by c.kind, c.item, c.changed_at desc
    ), saved as (
      insert into public.user_progress as mine (user_id, kind, item, data, changed_at)
      select (select auth.uid()), i.kind, i.item, i.data, i.changed_at from incoming i
      on conflict (user_id, kind, item) do update
        set data = excluded.data, changed_at = excluded.changed_at
        where excluded.changed_at >= mine.changed_at
      returning mine.kind, mine.item
    )
    select i.kind, i.item from incoming i
    where not exists (select 1 from saved s where s.kind = i.kind and s.item = i.item);
end;
$$;
revoke execute on function public.push_progress(jsonb) from public, anon;
grant execute on function public.push_progress(jsonb) to authenticated;

-- Deletes the caller's own account; every row above goes with it.
create function public.delete_my_account()
returns void
language plpgsql
security definer
set search_path = ''
as $$
begin
  if auth.uid() is null then
    raise exception 'not signed in' using errcode = '28000';
  end if;
  delete from auth.users where id = auth.uid();
end;
$$;
revoke execute on function public.delete_my_account() from public, anon;
grant execute on function public.delete_my_account() to authenticated;

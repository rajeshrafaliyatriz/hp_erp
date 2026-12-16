"""
Independent oracle for the Process Builder's graph validator (Track A, step A5).

Writes random process graphs together with the verdicts that networkx (an independent, widely used graph library) gives for the properties the validator claims to check.
A PHP test (tests/Feature/ProcessBuilder/GraphOracleTest.php) loads them and requires App\\Domain\\Process\\Graph\\GraphValidator to agree on EVERY graph.

The verdicts are computed with networkx primitives only (descendants, ancestors, strongly connected components, is_directed_acyclic_graph, degrees). Nothing here
re-implements the validator's own walk, so a mistake in one is not copied into the other.

Properties (one per validator code):
  start_count / one_start      how many Start steps (no_start, many_starts)
  has_end                      at least one End step (no_end)
  unreachable                  steps nothing leads to from the single Start (unreachable); only judged when there is exactly one Start
  no_outgoing                  steps other than an End with no way out (no_outgoing)
  no_incoming                  steps other than the Start that nothing leads to (no_incoming)
  acyclic                      no loop anywhere (cycle)
  trapped                      steps on a loop from which no End can be reached (dead_end)
  all_reach_end                every step can reach an End (an End reaches itself) = no no_outgoing and no dead_end
  decision_bad                 decisions without two or more ways out that all carry a name (decision_branches)
  publishable                  none of the above is wrong (a person is always named for the steps that need one - the steps a person does and Notify - and titles are short, so only the structure can fail)

Usage (python 3.13, networkx 3.6.1; run isolated so no stray module on the path is imported):
  python -I gen_graphs.py --count 5200 --seed 20261215 --out FULL.json --sample 300 --sample-out SAMPLE.json
"""

import argparse
import json
import random
import sys

import networkx as nx

HUMAN = ["task", "approval", "decision", "milestone"]
OTHER = ["notification", "wait_delay", "sop_reference", "policy_reference", "rule_reference"]


def build(nodes, edges):
    """nodes: list of (key, type); edges: list of (source, target, label)."""
    g = nx.MultiDiGraph()
    for key, kind in nodes:
        g.add_node(key, kind=kind)
    for source, target, label in edges:
        g.add_edge(source, target, label=label)
    return g


def verdict(g):
    kinds = nx.get_node_attributes(g, "kind")
    starts = [n for n in g if kinds[n] == "start"]
    ends = [n for n in g if kinds[n] == "end"]

    out = {"start_count": len(starts), "has_end": len(ends) >= 1}

    if len(starts) == 1:
        reachable = nx.descendants(g, starts[0]) | {starts[0]}
        out["unreachable"] = sorted(set(g) - reachable)
    else:
        out["unreachable"] = []

    out["no_outgoing"] = sorted(n for n in g if kinds[n] != "end" and g.out_degree(n) == 0)
    out["no_incoming"] = sorted(n for n in g if kinds[n] != "start" and g.in_degree(n) == 0)
    out["acyclic"] = nx.is_directed_acyclic_graph(g)

    reaching = set()
    for end in ends:
        reaching |= nx.ancestors(g, end) | {end}
    out["all_reach_end"] = reaching == set(g)

    on_loop = set()
    simple = nx.DiGraph(g)
    for component in nx.strongly_connected_components(simple):
        if len(component) > 1:
            on_loop |= component
    on_loop |= {n for n in g if simple.has_edge(n, n)}
    out["trapped"] = sorted(n for n in on_loop if n not in reaching)

    bad = []
    for n in g:
        if kinds[n] != "decision":
            continue
        labels = [data["label"] for _, _, data in g.out_edges(n, data=True)]
        if len(labels) < 2 or any(label is None or str(label).strip() == "" for label in labels):
            bad.append(n)
    out["decision_bad"] = sorted(bad)

    out["publishable"] = (
        len(starts) == 1
        and len(ends) >= 1
        and out["unreachable"] == []
        and out["no_outgoing"] == []
        and out["no_incoming"] == []
        and out["acyclic"]
        and out["all_reach_end"]
        and out["decision_bad"] == []
    )

    return out


def as_record(index, g, family):
    kinds = nx.get_node_attributes(g, "kind")
    steps = []
    for n in g:
        human = kinds[n] in HUMAN or kinds[n] == "notification"   # a Notify step names the one person it tells (15 Dec 2026: the validator asks for one)
        steps.append({
            "node_key": n,
            "step_type": kinds[n],
            "title": "Step " + n,
            "assignee_type": "specific_user" if human else None,
            "assignee_value": "7" if human else None,
        })
    edges = [{"source_node_key": s, "target_node_key": t, "label": d["label"]} for s, t, d in g.edges(data=True)]
    return {"id": index, "family": family, "steps": steps, "edges": edges, "verdict": verdict(g)}


# ── families of graphs ───────────────────────────────────────────────────────────────────────────

def layered_valid(rng):
    """A graph that should be publishable: one Start, forward edges only, every step reachable and able to finish, decisions with named ways."""
    count = rng.randint(3, 14)
    keys = [f"n{i}" for i in range(count)]
    nodes = [(keys[0], "start")]
    middle = keys[1:-1]
    for key in middle:
        nodes.append((key, rng.choice(HUMAN + HUMAN + OTHER)))
    nodes.append((keys[-1], "end"))
    if count > 5 and rng.random() < 0.3:
        extra = rng.randrange(1, count - 1)
        nodes[extra] = (keys[extra], "end")   # a second End

    edges = []
    kinds = dict(nodes)
    ends = [k for k in keys if kinds[k] == "end"]
    for i in range(1, count):
        if kinds[keys[i]] == "start":
            continue
        source = keys[rng.randrange(0, i)]
        edges.append([source, keys[i], None])
    for i in range(count - 1):
        if kinds[keys[i]] == "end":
            continue
        if not any(e[0] == keys[i] for e in edges):
            target = keys[rng.randrange(i + 1, count)]
            edges.append([keys[i], target, None])
    for _ in range(rng.randint(0, count // 2)):
        i = rng.randrange(0, count - 1)
        j = rng.randrange(i + 1, count)
        if kinds[keys[i]] != "end":
            edges.append([keys[i], keys[j], None])

    # give every decision two or more named ways out
    for key in keys:
        if kinds[key] != "decision":
            continue
        mine = [e for e in edges if e[0] == key]
        index = keys.index(key)
        while len(mine) < 2:
            target = keys[rng.randrange(index + 1, count)]
            edge = [key, target, None]
            edges.append(edge)
            mine.append(edge)
        for n, edge in enumerate(mine):
            edge[2] = ["Yes", "No", "Later", "Never"][n % 4]
    return nodes, [tuple(e) for e in edges]


def mutated(rng):
    nodes, edges = layered_valid(rng)
    edges = [list(e) for e in edges]
    nodes = list(nodes)
    for _ in range(rng.randint(1, 3)):
        kind = rng.choice(["drop_edge", "back_edge", "second_start", "no_end", "island", "self_loop", "unname", "retype", "detach", "second_end", "drop_start"])
        keys = [k for k, _ in nodes]
        if kind == "drop_edge" and edges:
            edges.pop(rng.randrange(len(edges)))
        elif kind == "back_edge" and len(keys) > 2:
            i, j = sorted(rng.sample(range(len(keys)), 2))
            edges.append([keys[j], keys[i], None])
        elif kind == "second_start":
            i = rng.randrange(1, len(nodes))
            nodes[i] = (keys[i], "start")
        elif kind == "no_end":
            nodes = [(k, "task" if t == "end" else t) for k, t in nodes]
        elif kind == "island":
            a, b = f"x{rng.randrange(100)}", f"y{rng.randrange(100)}"
            if a not in keys and b not in keys and a != b:
                nodes += [(a, "task"), (b, "task")]
                edges += [[a, b, None], [b, a, None]] if rng.random() < 0.5 else [[a, b, None]]
        elif kind == "self_loop":
            k = rng.choice(keys)
            edges.append([k, k, None])
        elif kind == "unname":
            named = [e for e in edges if e[2] is not None]
            if named:
                rng.choice(named)[2] = rng.choice([None, "", "   "])
        elif kind == "retype":
            i = rng.randrange(len(nodes))
            nodes[i] = (keys[i], rng.choice(["start", "end", "decision", "task", "approval", "wait_delay"]))
        elif kind == "detach":
            k = rng.choice(keys)
            edges = [e for e in edges if e[0] != k and e[1] != k]
        elif kind == "second_end":
            i = rng.randrange(len(nodes))
            nodes[i] = (keys[i], "end")
        elif kind == "drop_start":
            nodes = [(k, "task" if t == "start" else t) for k, t in nodes]
    return nodes, [tuple(e) for e in edges]


def noise(rng):
    """Anything at all: random types, random edges, a Start and an End only most of the time."""
    count = rng.randint(2, 10)
    keys = [f"m{i}" for i in range(count)]
    pool = ["start", "end"] + HUMAN + OTHER
    nodes = [(k, rng.choice(pool)) for k in keys]
    if rng.random() < 0.8:
        nodes[0] = (keys[0], "start")
    if rng.random() < 0.8:
        nodes[-1] = (keys[-1], "end")
    edges = []
    density = rng.choice([0.1, 0.2, 0.35])
    for a in keys:
        for b in keys:
            if rng.random() < density:
                edges.append((a, b, rng.choice([None, None, "Yes", "No", ""])))
    return nodes, edges


FAMILIES = [("layered", layered_valid, 0.30), ("mutated", mutated, 0.45), ("noise", noise, 0.25)]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--count", type=int, default=5200)
    parser.add_argument("--seed", type=int, default=20261215)
    parser.add_argument("--out", required=True)
    parser.add_argument("--sample", type=int, default=300)
    parser.add_argument("--sample-out", required=True)
    args = parser.parse_args()

    rng = random.Random(args.seed)
    records = []
    for i in range(args.count):
        roll = rng.random()
        total = 0.0
        for name, make, share in FAMILIES:
            total += share
            if roll <= total:
                break
        nodes, edges = make(rng)
        records.append(as_record(i, build(nodes, edges), name))

    # a sample that covers every combination of verdicts the full set has, round robin, so 300 graphs are not 300 valid ones
    def signature(r):
        v = r["verdict"]
        return (min(v["start_count"], 2), v["has_end"], not v["unreachable"], not v["no_outgoing"], not v["no_incoming"], v["acyclic"], bool(v["trapped"]), not v["decision_bad"], v["publishable"])

    buckets = {}
    for record in records:
        buckets.setdefault(signature(record), []).append(record)
    # a fifth of the sample is graphs that ARE fit to publish (agreeing on "invalid" proves little if "valid" is never shown), the rest is spread over every other combination
    sample = []
    good = buckets.pop(next(key for key in buckets if key[-1]), [])
    sample.extend(good[: args.sample // 5])
    order = sorted(buckets)
    while len(sample) < args.sample and any(buckets.values()):
        for key in order:
            if buckets[key] and len(sample) < args.sample:
                sample.append(buckets[key].pop(0))

    with open(args.out, "w", encoding="utf-8") as handle:
        json.dump({"seed": args.seed, "generator": "gen_graphs.py", "networkx": nx.__version__, "graphs": records}, handle, separators=(",", ":"))
    with open(args.sample_out, "w", encoding="utf-8") as handle:
        json.dump({"seed": args.seed, "generator": "gen_graphs.py", "networkx": nx.__version__, "graphs": sample}, handle, indent=0, separators=(",", ":"))

    stats = {
        "graphs": len(records),
        "publishable": sum(r["verdict"]["publishable"] for r in records),
        "no_start": sum(r["verdict"]["start_count"] == 0 for r in records),
        "many_starts": sum(r["verdict"]["start_count"] > 1 for r in records),
        "no_end": sum(not r["verdict"]["has_end"] for r in records),
        "with_unreachable": sum(bool(r["verdict"]["unreachable"]) for r in records),
        "with_no_outgoing": sum(bool(r["verdict"]["no_outgoing"]) for r in records),
        "with_no_incoming": sum(bool(r["verdict"]["no_incoming"]) for r in records),
        "cyclic": sum(not r["verdict"]["acyclic"] for r in records),
        "with_trapped": sum(bool(r["verdict"]["trapped"]) for r in records),
        "bad_decision": sum(bool(r["verdict"]["decision_bad"]) for r in records),
        "sample": len(sample),
    }
    print(json.dumps(stats, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())

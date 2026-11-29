import { decryptString } from '../../crypto';
import { listEntries } from '../encryptedList';
import type { FieldValue, GraphEdge } from './types';

/**
 * Connection-to-connection edges come from the relationship fields the owner chose for the graph. Those lists
 * are end-to-end encrypted, so they are decrypted here and returned as undirected edges (one per pair, however
 * many fields or sides list it). Values that fail to decrypt are skipped.
 */
export async function buildRelationshipEdges(
  fieldValues: FieldValue[],
  getRecordKey: (connectionId: string) => Promise<CryptoKey>,
): Promise<GraphEdge[]> {
  const pairs = new Map<string, GraphEdge>();
  for (const value of fieldValues) {
    if (value.type !== 'relationship' && value.type !== 'connection') continue;

    try {
      const plain = await decryptString(await getRecordKey(value.connection_id), value.value_ciphertext);
      for (const other of value.type === 'relationship' ? listEntries(plain) : [plain.trim()]) {
        if (!other || other === value.connection_id) continue;
        const [from, to] = [value.connection_id, other].sort();
        pairs.set(`${from}|${to}`, { from, to, kind: 'mutual' });
      }
    } catch (error) {
      console.error(error);
    }
  }

  return [...pairs.values()];
}

/**
 * One-way edges from the 'introducer' fields: each connection points at the connections and sources it led to
 * meeting or discovering. Directed, so A listing B and B listing A are two edges, not one. Undecryptable values are skipped.
 */
export async function buildIntroducerEdges(
  fieldValues: FieldValue[],
  getRecordKey: (connectionId: string) => Promise<CryptoKey>,
): Promise<GraphEdge[]> {
  const edges = new Map<string, GraphEdge>();
  for (const value of fieldValues) {
    if (value.type !== 'introducer') continue;

    try {
      const plain = await decryptString(await getRecordKey(value.connection_id), value.value_ciphertext);
      for (const target of listEntries(plain)) {
        if (target && target !== value.connection_id) edges.set(`${value.connection_id}>${target}`, { from: value.connection_id, to: target, kind: 'introducer' });
      }
    } catch (error) {
      console.error(error);
    }
  }

  return [...edges.values()];
}

/**
 * Plain edges from the 'source' fields: each connection is linked to the sources it is part of but was not met through
 * (that link is the connection's own sources list). No direction. Undecryptable values are skipped.
 */
export async function buildMembershipEdges(
  fieldValues: FieldValue[],
  getRecordKey: (connectionId: string) => Promise<CryptoKey>,
): Promise<GraphEdge[]> {
  const edges = new Map<string, GraphEdge>();
  for (const value of fieldValues) {
    if (value.type !== 'source') continue;

    try {
      const plain = await decryptString(await getRecordKey(value.connection_id), value.value_ciphertext);
      for (const source of listEntries(plain)) {
        if (source) edges.set(`${value.connection_id}>${source}`, { from: value.connection_id, to: source, kind: 'member' });
      }
    } catch (error) {
      console.error(error);
    }
  }

  return [...edges.values()];
}

<?php

declare(strict_types=1);

namespace Drupal\Tests\node_tree\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Saving a tree node fills its identifier and keeps the parent's in step.
 *
 * A "folder" node type with a parent reference, an identifier field and a
 * parent identifier field forms the tree; a "page" node type carries the
 * same fields but is not a tree bundle.
 *
 * @group node_tree
 */
#[RunTestsInSeparateProcesses]
final class NodeTreeSaveTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'filter', 'text', 'node', 'node_tree'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['node_tree']);
    NodeType::create(['type' => 'folder', 'name' => 'Folder'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_parent',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_code',
      'entity_type' => 'node',
      'type' => 'string',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_parent_code',
      'entity_type' => 'node',
      'type' => 'string',
    ])->save();
    foreach (['folder', 'page'] as $bundle) {
      FieldConfig::create([
        'field_name' => 'field_parent',
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => 'Parent',
        'settings' => [
          'handler' => 'default:node',
          'handler_settings' => ['target_bundles' => ['folder' => 'folder']],
        ],
      ])->save();
      FieldConfig::create([
        'field_name' => 'field_code',
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => 'Code',
      ])->save();
      FieldConfig::create([
        'field_name' => 'field_parent_code',
        'entity_type' => 'node',
        'bundle' => $bundle,
        'label' => 'Parent code',
      ])->save();
    }
    $this->config('node_tree.settings')
      ->set('bundles', ['folder'])
      ->set('parent_field', 'field_parent')
      ->set('id_field', 'field_code')
      ->set('parent_id_field', 'field_parent_code')
      ->save();
  }

  /**
   * A node saved without an identifier gets its uuid; a given one is kept.
   */
  public function testIdentifierFilledFromUuid(): void {
    $root = $this->folder('Root');
    $this->assertSame($root->uuid(), $root->get('field_code')->value);
    $this->assertSame($root->uuid(), $this->reload($root)->get('field_code')->value);

    $given = $this->folder('Given', code: 'given');
    $this->assertSame('given', $given->get('field_code')->value);

    // An identifier emptied on an existing node is filled again.
    $given->set('field_code', '  ')->save();
    $this->assertSame($given->uuid(), $this->reload($given)->get('field_code')->value);
  }

  /**
   * The parent identifier follows the parent reference.
   */
  public function testParentIdentifierFollowsReference(): void {
    $a = $this->folder('A', code: 'a');
    $b = $this->folder('B', code: 'b');

    // A new node with a parent and no parent identifier: filled.
    $child = $this->folder('Child', parent: $a);
    $this->assertSame('a', $this->parentCode($child));

    // A new node carrying a parent identifier but no reference (an import's
    // first pass, before the parents are linked): kept as given.
    $orphan = $this->folder('Orphan', parent_code: 'b');
    $this->assertSame('b', $this->parentCode($orphan));
    $this->assertTrue($this->reload($orphan)->get('field_parent')->isEmpty());

    // Linking the reference afterwards: the identifier is the parent's.
    $orphan->set('field_parent', $a->id())->save();
    $this->assertSame('a', $this->parentCode($orphan));

    // Re-parenting through the reference.
    $child->set('field_parent', $b->id())->save();
    $this->assertSame('b', $this->parentCode($child));

    // Making the node a root: cleared, since it held the old parent's.
    $child->set('field_parent', NULL)->save();
    $this->assertSame('', $this->parentCode($child));

    // The parent identifier changed to one the site cannot resolve while the
    // reference is removed (an import moving the node under a parent it does
    // not know): the identifier is the only record of that parent, kept.
    $child->set('field_parent', $a->id())->save();
    $this->assertSame('a', $this->parentCode($child));
    $child->set('field_parent_code', 'unknown')->set('field_parent', NULL)->save();
    $this->assertSame('unknown', $this->parentCode($child));

    // The parent identifier changed on its own, the reference untouched (an
    // import's first pass over an existing node): kept for the second pass.
    $child->set('field_parent', $a->id())->save();
    $this->assertSame('a', $this->parentCode($child));
    $child->set('field_parent_code', 'b')->save();
    $this->assertSame('b', $this->parentCode($child));
    $this->assertSame($a->id(), $this->reload($child)->get('field_parent')->target_id);

    // An empty parent identifier with a reference: filled on save.
    $child->set('field_parent_code', NULL)->save();
    $this->assertSame('a', $this->parentCode($child));

    // A parent itself saved without an identifier: the child gets the uuid
    // the parent was given.
    $anon = $this->folder('Anonymous');
    $leaf = $this->folder('Leaf', parent: $anon);
    $this->assertSame($anon->uuid(), $this->parentCode($leaf));
  }

  /**
   * Nodes of other bundles, and fields not configured, are left alone.
   */
  public function testOtherBundlesAndUnconfiguredFieldsAreLeftAlone(): void {
    $a = $this->folder('A', code: 'a');

    $page = Node::create(['type' => 'page', 'title' => 'Page', 'field_parent' => $a->id()]);
    $page->save();
    $page = $this->reload($page);
    $this->assertTrue($page->get('field_code')->isEmpty());
    $this->assertTrue($page->get('field_parent_code')->isEmpty());

    $this->config('node_tree.settings')->set('parent_id_field', '')->save();
    $child = $this->folder('Child', parent: $a);
    $this->assertSame($child->uuid(), $child->get('field_code')->value);
    $this->assertSame('', $this->parentCode($child));

    $this->config('node_tree.settings')->set('id_field', 'uuid')->save();
    $plain = $this->folder('Plain');
    $this->assertTrue($this->reload($plain)->get('field_code')->isEmpty());
  }

  /**
   * Creates and saves a folder node.
   */
  private function folder(string $title, ?NodeInterface $parent = NULL, ?string $code = NULL, ?string $parent_code = NULL): NodeInterface {
    $node = Node::create([
      'type' => 'folder',
      'title' => $title,
      'field_parent' => $parent?->id(),
      'field_code' => $code,
      'field_parent_code' => $parent_code,
    ]);
    $node->save();
    return $node;
  }

  /**
   * The node as stored.
   */
  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    $reloaded = $storage->load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * The stored parent identifier of a node ('' when empty).
   */
  private function parentCode(NodeInterface $node): string {
    return (string) $this->reload($node)->get('field_parent_code')->getString();
  }

}

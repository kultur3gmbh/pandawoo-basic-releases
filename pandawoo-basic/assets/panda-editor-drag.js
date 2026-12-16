/** Shared pointer drag adapter. Works across same-origin, sandboxed preview frames. */
(function(){
 'use strict';
 var api=window.PandaEditorUI=window.PandaEditorUI||{};
 api.bindPointerDrag=function(container,options){
  var state=null,suppressClick=false;
  container.addEventListener('dragstart',function(event){if(options.source(event.target))event.preventDefault();},true);
  container.addEventListener('click',function(event){if(suppressClick){suppressClick=false;event.preventDefault();event.stopImmediatePropagation();}},true);
  container.addEventListener('pointerdown',function(event){
   if(event.button!==0)return;var source=options.source(event.target);if(!source)return;
   state={source:source,x:event.clientX,y:event.clientY,id:event.pointerId,dragging:false,target:null};
   source.element.setPointerCapture(event.pointerId);event.preventDefault();
  });
  container.addEventListener('pointermove',function(event){
   if(!state||state.id!==event.pointerId)return;
   if(!state.dragging&&Math.hypot(event.clientX-state.x,event.clientY-state.y)<6)return;
   state.dragging=true;state.target=options.target(event.clientX,event.clientY,state.source);
   options.draw(state.target);event.preventDefault();
  });
  function finish(event,cancel){
   if(!state||state.id!==event.pointerId)return;var current=state;state=null;
   if(current.source.element.hasPointerCapture(event.pointerId))current.source.element.releasePointerCapture(event.pointerId);
   options.clear();
   if(current.dragging){suppressClick=true;setTimeout(function(){suppressClick=false;},100);if(!cancel&&current.target)options.drop(current.source,current.target);event.preventDefault();}
  }
  container.addEventListener('pointerup',function(event){finish(event,false);});
  container.addEventListener('pointercancel',function(event){finish(event,true);});
 };
}());
